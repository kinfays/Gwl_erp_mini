<?php

namespace App\Services\Commercial;

use App\Jobs\Commercial\ProcessBillingUpload;
use App\Models\AuditLog;
use App\Models\ComUpload;
use App\Models\Permission;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The Detailed Billing Report upload (docs/23-module-commercial.md section 5): stage -> analyze (queued) -> publish, plus
 * void, discard, the retention purges and rebuildFacts() (after a change of the category groups). The ONLY writer of com_uploads, com_customer_months and the three fact tables, and
 * analyze() is the ONLY place the rules of the file live (layout, one month, region, district names, reconciliation,
 * duplicates, formulas, caps).
 *
 * Nothing here ever writes an account name or number into an audit row, a log line, a notice or a problem message: problems
 * name the route (district + code), the field and the sheet row; audit rows hold ids, the period and counts.
 */
class BillingUploadService
{
    public const DISK = 'local';

    public const FOLDER = 'com-uploads';

    /** The columns read, by the header text of the file (read by NAME, never by position: the layout has spacer columns). */
    public const HEADERS = [
        'account_no' => 'Account #',
        'meter_no' => 'Meter #',
        'account_name' => 'Account Name',
        'service_category' => 'Service Category',
        'account_status' => 'Status',
        'meter_status' => 'Meter Status',
        'previous_reading' => 'Previous Reading',
        'current_reading' => 'Current Reading',
        'consume' => 'Consume',
        'rate' => 'Rate',
        'water_charge' => 'Water Charge',
        'rural_water' => 'Rural Water (2%)',
        'fire_fighting' => 'Fire Fighting (1%)',
        'sewage' => 'Sewage (35%)',
        'service_charge' => 'Service Charge',
        'month_total' => 'Month Total',
        'previous_balance' => 'Previous Balance',
        'paid_this_month' => 'Paid This Month',
        'prev_month_payment' => 'Prev Month Payment',
        'offset_payment' => 'Offset Payment',
        'adjusted' => 'Adjusted',
        'balance_due' => 'Balance Due',
        'bill_month' => 'Bill Month',
        'last_read_date' => 'Last Read Date',
        'last_act_date' => 'Last Act Date',
        'last_pay_date' => 'Last Pay Date',
        'bill_status' => 'Bill Status',
    ];

    /** Columns the module needs; the rest may be missing (a warning). */
    public const REQUIRED = [
        'account_no', 'account_name', 'service_category', 'account_status', 'meter_status', 'consume', 'water_charge',
        'rural_water', 'fire_fighting', 'sewage', 'service_charge', 'month_total', 'previous_balance', 'paid_this_month',
        'adjusted', 'balance_due', 'last_pay_date', 'bill_status',
    ];

    /** Month Total must equal the sum of these on every row. */
    public const CHARGES = ['water_charge', 'rural_water', 'fire_fighting', 'sewage', 'service_charge'];

    /** A route's subtotal row must equal the sum of its rows for these (and the customer count). */
    public const SUBTOTAL_FIELDS = ['consume', 'month_total', 'paid_this_month', 'balance_due'];

    /** Optional payment columns that, with Paid This Month, make up Total Payments (CommercialKpiService::totalPayments()). */
    public const PAYMENT_PARTS = ['prev_month_payment', 'offset_payment'];

    public const TOLERANCE = '0.01';

    /** Most problems listed (the count is always complete). */
    public const MAX_LISTED = 200;

    private const PROGRESS_EVERY = 2000;

    public function __construct(
        protected CommercialScope $scope,
        protected DistrictResolver $resolver,
        protected BillingFileReader $reader,
    ) {}

    // ================================================================== stage

    /**
     * Stores the file on the private disk (random name), creates the upload and queues the reading. Needs commercial.upload AND
     * the regional-office reach; super_admin names the region (anyone else's pick is ignored: it is always their own region).
     */
    public function stage(User $actor, UploadedFile $file, int|string|null $regionId = null): ComUpload
    {
        abort_unless($this->scope->can($actor, 'commercial.upload'), 403, 'You do not have permission to upload the billing report.');
        abort_unless($this->scope->writesForRegion($actor), 403, 'The monthly billing report is uploaded by the regional office.');

        if ($this->scope->seesAll($actor)) {
            if (! $regionId) {
                throw ValidationException::withMessages(['region' => 'Choose the region this file is for.']);
            }
        } else {
            $regionId = $this->scope->ownRegionId($actor);
        }

        $region = $this->scope->authorizeRegionWrite($actor, (int) $regionId);

        $maxBytes = max(1, (int) config('gwl.commercial_upload_max_mb', 40)) * 1024 * 1024;

        if (strtolower((string) $file->getClientOriginalExtension()) !== 'xlsx' || ! $this->looksLikeXlsx($file->getRealPath())) {
            throw ValidationException::withMessages(['file' => 'Upload the Detailed Billing Report as an Excel .xlsx file.']);
        }

        if ($file->getSize() > $maxBytes) {
            throw ValidationException::withMessages(['file' => 'The file is larger than '.config('gwl.commercial_upload_max_mb').' MB.']);
        }

        $hash = hash_file('sha256', $file->getRealPath());
        $path = $file->storeAs(self::FOLDER, Str::random(40).'.xlsx', self::DISK);

        $upload = ComUpload::query()->create([
            'region_id' => $region->id,
            'status' => ComUpload::QUEUED,
            'original_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 200),
            'stored_path' => $path,
            'file_size' => (int) $file->getSize(),
            'file_hash' => $hash,
            'uploaded_by_user_id' => $actor->id,
            'progress_note' => 'Waiting to be read.',
        ]);

        AuditLog::record('commercial.upload', Permission::MODULE_COMMERCIAL, ComUpload::class, $upload->id, null, null, [
            'region_id' => $region->id,
            'file_bytes' => (int) $file->getSize(),
        ]);

        ProcessBillingUpload::dispatch($upload->id)->afterCommit();

        return $upload;
    }

    // ================================================================== analyze (every rule of the file)

    /**
     * Reads the staged file (streamed), checks it and, when it adds up, stores the customer rows and the facts, leaving the
     * upload `pending` with its checks and a preview. A file that does not add up is left `pending` with its blockers and no
     * rows. A file that cannot be read at all ends `failed`. The staged file is deleted either way.
     */
    public function analyze(int $uploadId): void
    {
        $upload = ComUpload::query()->find($uploadId);

        if (! $upload || ! in_array($upload->status, [ComUpload::QUEUED, ComUpload::PROCESSING], true)) {
            return;
        }

        $upload->forceFill(['status' => ComUpload::PROCESSING, 'rows_read' => 0, 'progress_note' => 'Reading the file...'])->save();

        try {
            $this->read($upload);
        } catch (Throwable $e) {
            Log::warning('Commercial billing upload could not be read', ['upload_id' => $upload->id, 'error' => class_basename($e)]);
            $this->purgeCustomerRows($upload->id);
            DB::table('com_uploads')->where('id', $upload->id)->update([
                'status' => ComUpload::FAILED,
                'progress_note' => 'The file could not be read. Make sure it is the Detailed Billing Report saved as .xlsx, then upload it again.',
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            $this->deleteStagedFile($upload->fresh() ?? $upload);
        }
    }

    protected function read(ComUpload $upload): void
    {
        $path = Storage::disk(self::DISK)->path((string) $upload->stored_path);
        $maxRows = max(1, (int) config('gwl.commercial_upload_max_rows', 200000));

        $s = new class
        {
            public array $blockers = [];

            public int $blockerCount = 0;

            public array $warnings = [];

            public ?Carbon $period = null;

            public bool $filterSeen = false;

            public bool $fatal = false;

            /** @var array<string, int> normalised header -> column index */
            public array $columns = [];

            /** @var array<string, array{0: int, 1: int}> field -> [first, last] column index */
            public array $ranges = [];

            public ?array $route = null;

            /** @var array<string, int> account no -> first row */
            public array $accounts = [];

            /** @var array<string, array{district_id: int|null, message: string|null}> */
            public array $districtNames = [];

            /** @var array<string, int> category code ('' = blank) not in com_category_groups -> customers */
            public array $unmappedCategories = [];

            /** @var array<string, int> category code => customers, for every row whose category is not counted */
            public array $notCountedCategories = [];

            /** The file has no Prev Month Payment / Offset Payment column: collection is Paid This Month only. */
            public bool $paymentsPartial = false;

            /** A file read now keeps ESTIMATE and ESTIMATED apart, so the two estimates can be split. */
            public bool $estimatesSplit = true;

            public array $routeKeys = [];

            /** @var array<string, int> district id (or file name) + code -> first row */
            public array $openedRoutes = [];

            public array $routeFacts = [];

            public array $categoryFacts = [];

            public array $meterFacts = [];

            public array $preview = [];

            public array $buffer = [];

            public int $customers = 0;

            public int $sinceExtraTotal = 0;

            public int $rows = 0;
        };

        // The groups are read once for the whole file (a queued job may outlive an edit of the mapping).
        CategoryGroups::flush();

        foreach ($this->reader->rows($path) as $line) {
            $s->rows++;

            if ($s->rows > $maxRows) {
                $this->block($s, null, 'rows', null, null, null, 'The file has more than '.number_format($maxRows).' rows. Upload one month of one region per file.');
                $s->fatal = true;

                break;
            }

            if ($s->rows % self::PROGRESS_EVERY === 0) {
                DB::table('com_uploads')->where('id', $upload->id)->update([
                    'rows_read' => $s->rows,
                    'progress_note' => 'Reading the file: '.number_format($s->rows).' rows so far.',
                    'updated_at' => now(),
                ]);
            }

            $cells = array_filter($line['cells'], fn ($value) => $value !== null && $value !== '');

            if ($line['formulas'] !== []) {
                $this->block($s, $s->route['label'] ?? null, $this->fieldAt($s, $line['formulas'][0]) ?? 'cell', $line['row'], null, null,
                    'Row '.$line['row'].' holds a formula. Upload the report exactly as the billing system exported it (values only).');

                continue;
            }

            if ($cells === []) {
                continue;
            }

            if (! $s->filterSeen) {
                if ($this->readFilter($s, $upload, $cells, $line['row'])) {
                    if ($s->fatal) {
                        break;
                    }
                }

                continue;
            }

            if ($this->isHeaderRow($cells)) {
                $this->mapHeaders($s, $line['cells'], $line['row']);

                if ($s->fatal) {
                    break;
                }

                continue;
            }

            if (($count = $this->subtotalCount($cells)) !== null) {
                $this->closeRoute($s, $line, $count);

                continue;
            }

            if (($group = $this->groupRow($cells)) !== null) {
                $this->openRoute($s, $upload, $group, $line['row']);

                continue;
            }

            if ($s->columns !== [] && $this->isCustomerRow($s, $line['cells'])) {
                $this->customerRow($s, $upload, $line);
            }
        }

        if (! $s->filterSeen && ! $s->fatal) {
            $this->block($s, null, 'filter', null, null, null, 'The "BILL PERIOD: ... REGION: ..." cell was not found. Upload the Detailed Billing Report as the billing system exported it.');
        }

        if ($s->route !== null && ! $s->route['closed']) {
            $this->block($s, $s->route['label'], 'Customer Count', $s->route['row'], null, null, 'The route '.$s->route['label'].' has no "Customer Count" subtotal row.');
        }

        if ($s->customers === 0 && ! $s->fatal) {
            $this->block($s, null, 'customers', null, null, null, 'No customer rows were found in the file.');
        }

        $sheet = $this->reader->sheetName();

        if ($sheet !== null && $sheet !== BillingFileReader::EXPECTED_SHEET) {
            $this->warn($s, 'The sheet is called "'.mb_substr($sheet, 0, 40).'" instead of "'.BillingFileReader::EXPECTED_SHEET.'". It was read as the report.');
        }

        if ($s->notCountedCategories !== []) {
            // To the uploader only (the Uploads screen), customers only, never an amount, so a new Private category cannot
            // disappear unnoticed. Every row is still in the file's reconciliation above.
            $this->warn($s, self::notCountedSentence(self::notCountedList($s->notCountedCategories)));
        }

        $same = ComUpload::query()
            ->where('region_id', $upload->region_id)
            ->where('file_hash', $upload->file_hash)
            ->whereKeyNot($upload->id)
            ->whereNotIn('status', [ComUpload::DISCARDED, ComUpload::FAILED])
            ->latest('id')
            ->first();

        if ($same) {
            $this->warn($s, 'This is the same file as upload #'.$same->id.($same->period_month ? ' ('.Period::label($same->period_month).')' : '').'.');
        }

        $this->finish($upload, $s);
    }

    /** The filter cell "BILL PERIOD: July-2026 - July-2026 / REGION: ACCRA WEST": one month, not in the future, this region. */
    protected function readFilter(object $s, ComUpload $upload, array $cells, int $row): bool
    {
        $text = collect($cells)->filter(fn ($value) => is_string($value) && stripos($value, 'BILL PERIOD') !== false)->first();

        if ($text === null) {
            return false;
        }

        $s->filterSeen = true;

        if (! preg_match('/BILL\s*PERIOD\s*:\s*([A-Za-z]+)[\s\-\/]+(\d{4})\s*-\s*([A-Za-z]+)[\s\-\/]+(\d{4})/i', $text, $m)) {
            $this->block($s, null, 'BILL PERIOD', $row, null, null, 'The bill period in the file could not be read.');
            $s->fatal = true;

            return true;
        }

        try {
            $start = Carbon::parse('1 '.$m[1].' '.$m[2])->startOfMonth();
            $end = Carbon::parse('1 '.$m[3].' '.$m[4])->startOfMonth();
        } catch (Throwable) {
            $this->block($s, null, 'BILL PERIOD', $row, null, null, 'The bill period in the file could not be read.');
            $s->fatal = true;

            return true;
        }

        if (! $start->equalTo($end)) {
            $this->block($s, null, 'BILL PERIOD', $row, Period::label($start), Period::label($end),
                'The file covers more than one month ('.Period::label($start).' to '.Period::label($end).'). Export and upload each month on its own.');
            $s->fatal = true;

            return true;
        }

        if ($start->greaterThan(today()->startOfMonth())) {
            $this->block($s, null, 'BILL PERIOD', $row, null, Period::label($start), 'The bill period '.Period::label($start).' is in the future.');
            $s->fatal = true;

            return true;
        }

        $s->period = Period::month($start);

        $regionName = preg_match('/REGION\s*:\s*([^\r\n]+)/i', $text, $r) ? trim($r[1]) : null;
        $region = $this->resolver->region($regionName);

        if (! $region) {
            $this->block($s, null, 'REGION', $row, null, mb_substr((string) $regionName, 0, 60),
                $regionName ? 'The region "'.mb_substr($regionName, 0, 60).'" in the file does not match a region of the ERP.' : 'The region in the file could not be read.');
            $s->fatal = true;

            return true;
        }

        if ((int) $region->id !== (int) $upload->region_id) {
            $this->block($s, null, 'REGION', $row, null, $region->region_name, 'This file is for '.$region->region_name.', not for the region you upload for. Each regional office uploads its own region.');
            $s->fatal = true;
        }

        return true;
    }

    protected function isHeaderRow(array $cells): bool
    {
        $keys = array_map(fn ($value) => is_string($value) ? self::headerKey($value) : '', $cells);

        return in_array(self::headerKey('Account #'), $keys, true) && in_array(self::headerKey('Account Name'), $keys, true);
    }

    protected function mapHeaders(object $s, array $cells, int $row): void
    {
        $byKey = [];

        foreach (self::HEADERS as $field => $label) {
            $byKey[self::headerKey($label)] = $field;
        }

        $columns = [];

        foreach ($cells as $index => $value) {
            if (is_string($value) && isset($byKey[self::headerKey($value)])) {
                $columns[$byKey[self::headerKey($value)]] ??= (int) $index;
            }
        }

        $missing = array_diff(self::REQUIRED, array_keys($columns));

        if ($missing !== []) {
            $this->block($s, null, 'headers', $row, null, null, 'These columns are missing from the header row: '.implode(', ', array_map(fn ($field) => self::HEADERS[$field], $missing)).'.');
            $s->fatal = true;

            return;
        }

        if ($s->columns === []) {
            foreach (array_diff(array_keys(self::HEADERS), array_keys($columns)) as $field) {
                $this->warn($s, in_array($field, self::PAYMENT_PARTS, true)
                    ? 'The column "'.self::HEADERS[$field].'" is not in the file, so this month\'s collection is Paid This Month only (it excludes prior-month and offset payments).'
                    : 'The column "'.self::HEADERS[$field].'" is not in the file (it is not needed).');
            }

            $s->paymentsPartial = array_diff(self::PAYMENT_PARTS, array_keys($columns)) !== [];
        }

        // A value is read from its header's column or, when a merged cell shifts it, the next filled cell before the next header.
        asort($columns);
        $ordered = array_keys($columns);
        $ranges = [];

        foreach ($ordered as $i => $field) {
            $next = isset($ordered[$i + 1]) ? $columns[$ordered[$i + 1]] - 1 : $columns[$field] + 3;
            $ranges[$field] = [$columns[$field], $next];
        }

        $s->columns = $columns;
        $s->ranges = $ranges;
    }

    /** "Customer Count: 1,089" anywhere in the row -> 1089. */
    protected function subtotalCount(array $cells): ?int
    {
        foreach ($cells as $value) {
            if (is_string($value) && preg_match('/CUSTOMER\s*COUNT\s*:\s*([\d,\s]+)/i', $value, $m)) {
                return (int) preg_replace('/\D/', '', $m[1]);
            }
        }

        return null;
    }

    /** "AMASAMAN 4601" (district name, a space, a 4-digit route code) alone in its row. */
    protected function groupRow(array $cells): ?array
    {
        if (count($cells) !== 1) {
            return null;
        }

        $value = reset($cells);

        return is_string($value) && preg_match('/^(.*\S)\s+(\d{4})$/u', trim($value), $m) && preg_match('/[A-Za-z]/', $m[1])
            ? ['district' => trim($m[1]), 'code' => $m[2]]
            : null;
    }

    protected function openRoute(object $s, ComUpload $upload, array $group, int $row): void
    {
        if ($s->route !== null && ! $s->route['closed']) {
            $this->block($s, $s->route['label'], 'Customer Count', $s->route['row'], null, null, 'The route '.$s->route['label'].' has no "Customer Count" subtotal row.');
        }

        $name = $group['district'];

        if (! array_key_exists($name, $s->districtNames)) {
            $found = $this->resolver->district((int) $upload->region_id, $name);
            $s->districtNames[$name] = ['district_id' => $found['district']?->id, 'district_name' => $found['district']?->district_name, 'message' => $found['message']];

            if (! $found['district']) {
                $this->block($s, $name.' '.$group['code'], 'district', $row, null, mb_substr($name, 0, 60), $found['message']);
            }
        }

        $label = $name.' '.$group['code'];

        // A route is district + code: the same code in ANOTHER district is a different route and is never added to this one.
        // Only the same code of the same district showing up again is one route, and its rows are added together.
        $routeKey = ($s->districtNames[$name]['district_id'] ?? $name).'|'.$group['code'];

        if (isset($s->openedRoutes[$routeKey])) {
            $this->warn($s, 'The route '.$label.' appears more than once (rows '.$s->openedRoutes[$routeKey].' and '.$row.'). Both parts are in the same district, so their figures are added together.');
        } else {
            $s->openedRoutes[$routeKey] = $row;
        }

        $s->route = [
            'label' => $label,
            'district_name' => $name,
            'district_id' => $s->districtNames[$name]['district_id'],
            'code' => $group['code'],
            'row' => $row,
            'closed' => false,
            'count' => 0,
            'sums' => array_fill_keys(self::SUBTOTAL_FIELDS, '0'),
        ];
    }

    protected function closeRoute(object $s, array $line, int $count): void
    {
        $route = $s->route;

        if ($route === null || $route['closed']) {
            // A total row outside a route (a district or grand total): checked against the whole file or the rows since the
            // previous such total. A difference is reported but does not block (the route subtotals are the binding check).
            if ($count !== $s->customers && $count !== $s->sinceExtraTotal) {
                $this->warn($s, 'Row '.$line['row'].' gives a customer count of '.number_format($count).', but '.number_format($s->customers).' customers were read.');
            }

            $s->sinceExtraTotal = 0;

            return;
        }

        if ($count !== $route['count']) {
            $this->block($s, $route['label'], 'Customer Count', $line['row'], number_format($count), number_format($route['count']),
                'The route '.$route['label'].' says '.number_format($count).' customers but has '.number_format($route['count']).' rows.');
        }

        foreach (self::SUBTOTAL_FIELDS as $field) {
            $raw = $this->value($s, $line['cells'], $field);

            if ($raw === null || $raw === '') {
                continue;
            }

            $printed = Decimal::of($raw);

            if ($printed === null || ! Decimal::within($printed, $route['sums'][$field], self::TOLERANCE)) {
                $this->block($s, $route['label'], self::HEADERS[$field], $line['row'],
                    $printed === null ? (string) $raw : Decimal::format($printed, 2), Decimal::format($route['sums'][$field], 2),
                    'The subtotal of '.self::HEADERS[$field].' of the route '.$route['label'].' does not equal the sum of its rows.');
            }
        }

        $s->route['closed'] = true;
    }

    protected function isCustomerRow(object $s, array $cells): bool
    {
        $account = $this->accountNo($this->value($s, $cells, 'account_no'));

        return $account !== null;
    }

    protected function customerRow(object $s, ComUpload $upload, array $line): void
    {
        $cells = $line['cells'];
        $row = $line['row'];
        $route = $s->route;
        $s->customers++;
        $s->sinceExtraTotal++;

        if ($route === null || $route['closed']) {
            $this->block($s, $route['label'] ?? null, 'route', $row, null, null, 'Row '.$row.' is a customer row outside a route (no "DISTRICT 1234" row before it).');

            return;
        }

        $s->route['count']++;
        $label = $route['label'];
        $account = $this->accountNo($this->value($s, $cells, 'account_no'));

        if (isset($s->accounts[$account])) {
            $this->block($s, $label, self::HEADERS['account_no'], $row, null, null, 'Row '.$row.': this account number already appears on row '.$s->accounts[$account].'.');
        } else {
            $s->accounts[$account] = $row;
        }

        $name = trim((string) $this->value($s, $cells, 'account_name'));

        if ($name === '') {
            $this->block($s, $label, self::HEADERS['account_name'], $row, null, null, 'Row '.$row.': the account name is blank.');
        }

        // Exact decimals for the checks; pesewas / m3 for storage.
        $exact = [];

        foreach (array_merge(self::CHARGES, ['month_total', 'previous_balance', 'paid_this_month', 'adjusted', 'balance_due', 'consume']) as $field) {
            $exact[$field] = Decimal::of($this->value($s, $cells, $field));

            if ($exact[$field] === null) {
                $this->block($s, $label, self::HEADERS[$field], $row, null, null, 'Row '.$row.': '.self::HEADERS[$field].' is not a number.');
                $exact[$field] = '0';
            }
        }

        $charges = '0';

        foreach (self::CHARGES as $field) {
            $charges = bcadd($charges, $exact[$field], 6);
        }

        if (! Decimal::within($charges, $exact['month_total'], self::TOLERANCE)) {
            $this->block($s, $label, self::HEADERS['month_total'], $row, Decimal::format($charges, 2), Decimal::format($exact['month_total'], 2),
                'Row '.$row.': Month Total is not the sum of the charge columns.');
        }

        foreach (self::SUBTOTAL_FIELDS as $field) {
            $s->route['sums'][$field] = bcadd($s->route['sums'][$field], $exact[$field], 6);
        }

        $category = CategoryGroups::normalise($this->value($s, $cells, 'service_category'));

        if (! CategoryGroups::isMapped($category)) {
            $s->unmappedCategories[$category] = ($s->unmappedCategories[$category] ?? 0) + 1;
        }

        $segment = CategoryGroups::segmentOf($category);

        if (! CategoryGroups::isCounted($segment)) {
            $s->notCountedCategories[$category] = ($s->notCountedCategories[$category] ?? 0) + 1;
        }

        $meter = Vocabulary::meterStatus($this->value($s, $cells, 'meter_status'));
        $bill = Vocabulary::billStatus($this->value($s, $cells, 'bill_status'));
        $status = mb_substr(trim((string) $this->value($s, $cells, 'account_status')), 0, 40) ?: null;
        $disconnected = Vocabulary::isDisconnected($status);
        $volume = Decimal::round($exact['consume'], 3);
        $pesewas = fn (string $exact) => (int) Decimal::round(bcmul($exact, '100', 6), 0);
        $parts = [];

        foreach (self::PAYMENT_PARTS as $field) {
            if (! isset($s->ranges[$field])) {
                $parts[$field] = null;

                continue;
            }

            $value = Decimal::of($this->value($s, $cells, $field));

            if ($value === null) {
                $this->block($s, $label, self::HEADERS[$field], $row, null, null, 'Row '.$row.': '.self::HEADERS[$field].' is not a number.');
                $value = '0';
            }

            $parts[$field] = $pesewas($value);
        }

        $customer = [
            'district_id' => $route['district_id'],
            'route_code' => $route['code'],
            'service_category' => $category,
            'segment' => $segment,
            'meter_status' => $meter,
            'bill_status' => $bill,
            'is_disconnected' => $disconnected,
            'consume' => $volume,
            'water_charge' => $pesewas($exact['water_charge']),
            'month_total' => $pesewas($exact['month_total']),
            'paid_this_month' => $pesewas($exact['paid_this_month']),
            'prev_month_payment' => $parts['prev_month_payment'],
            'offset_payment' => $parts['offset_payment'],
            'adjusted' => $pesewas($exact['adjusted']),
            'balance_due' => $pesewas($exact['balance_due']),
        ];

        $districtId = $route['district_id'];
        $districtName = $route['district_name'];

        // The preview (shown before publishing) counts every row in its totals (the file's own reconciliation); its group
        // columns and "counted" show only Private and Government.
        $p = &$s->preview[$districtName];
        $p ??= ['district_id' => $districtId, 'name' => $districtId ? ($s->districtNames[$districtName]['district_name'] ?? $districtName) : $districtName, 'routes' => []] + self::blankPreviewFigures();
        $p['routes'][$route['code']] = true;
        $this->addPreview($p, $segment, $customer);
        unset($p);
        $s->routeKeys[$districtName.'|'.$route['code']] = true;

        if ($districtId === null) {
            return;
        }

        $this->accumulate($s, $customer);

        // Customer rows are only worth writing while the file still adds up (a blocked upload keeps none).
        if ($s->blockerCount > 0 || $s->period === null) {
            return;
        }

        $s->buffer[] = [
            'upload_id' => $upload->id,
            'region_id' => $upload->region_id,
            'period_month' => Period::db($s->period),
            'district_id' => $districtId,
            'route_code' => $route['code'],
            'row_number' => $row,
            'account_no' => $account,
            'account_name' => mb_substr($name, 0, 200),
            'meter_no' => $this->text($this->value($s, $cells, 'meter_no'), 40),
            'service_category' => mb_substr($category, 0, 10),
            'account_status' => $status,
            'is_disconnected' => $disconnected,
            'meter_status' => $meter,
            'bill_status' => $bill,
            'previous_reading' => $this->reading($this->value($s, $cells, 'previous_reading')),
            'current_reading' => $this->reading($this->value($s, $cells, 'current_reading')),
            'consume' => $volume,
            'water_charge' => $customer['water_charge'],
            'month_total' => $customer['month_total'],
            'previous_balance' => $pesewas($exact['previous_balance']),
            'paid_this_month' => $customer['paid_this_month'],
            'prev_month_payment' => $customer['prev_month_payment'],
            'offset_payment' => $customer['offset_payment'],
            'adjusted' => $customer['adjusted'],
            'balance_due' => $customer['balance_due'],
            'last_read_date' => $this->date($s, $this->value($s, $cells, 'last_read_date')),
            'last_pay_date' => $this->date($s, $this->value($s, $cells, 'last_pay_date')),
        ];

        if (count($s->buffer) >= $this->chunkSize()) {
            $this->flush($s);
        }
    }

    /**
     * Adds one customer to the route, category and meter facts. Used by analyze() and by rebuildFacts(), so a fact is built
     * the same way whether the month is read from its file or rebuilt from its customer rows.
     *
     * @param  array{district_id: int, route_code: string, service_category: string, segment: string, meter_status: string, bill_status: string|null, is_disconnected: bool, consume: string, water_charge: int|null, month_total: int, paid_this_month: int, prev_month_payment: int|null, offset_payment: int|null, adjusted: int, balance_due: int}  $c
     */
    protected function accumulate(object $s, array $c): void
    {
        $districtId = (int) $c['district_id'];
        $collection = CommercialKpiService::totalPayments($c['paid_this_month'], $c['prev_month_payment'], $c['offset_payment']);
        $f = $c + [
            'billed' => $c['month_total'] > 0,
            'collection' => $collection,
            'unbilled' => Vocabulary::isUnbilled($c['bill_status']),
            'estimated' => Vocabulary::isEstimated($c['bill_status']),
            // null when the month's rows cannot tell the two estimates apart (read before they were kept apart)
            'estimate_no_meter' => $s->estimatesSplit ? Vocabulary::isEstimateNoMeter($c['bill_status']) : null,
            'estimate_system' => $s->estimatesSplit ? Vocabulary::isEstimateSystem($c['bill_status']) : null,
            'faulty' => Vocabulary::isFaultyOrNoMeter($c['meter_status']),
        ];

        $this->addFigures($s->routeFacts[$districtId.'|'.$c['route_code'].'|'.$c['segment']], $f, ['district_id' => $districtId, 'route_code' => $c['route_code'], 'segment' => $c['segment']]);
        $this->addFigures($s->categoryFacts[$districtId.'|'.$c['service_category']], $f, ['district_id' => $districtId, 'service_category' => $c['service_category'], 'segment' => $c['segment']]);

        $m = &$s->meterFacts[$districtId.'|'.$c['segment'].'|'.$c['meter_status']];
        $m ??= ['district_id' => $districtId, 'segment' => $c['segment'], 'meter_status' => $c['meter_status'], 'accounts' => 0, 'estimated_count' => 0, 'billing' => 0, 'collection' => 0];
        $m['accounts']++;
        $m['estimated_count'] += $f['estimated'] ? 1 : 0;
        $m['billing'] += $c['month_total'];
        $m['collection'] += $collection;
        unset($m);
    }

    /** @param array<string, mixed>|null $bucket */
    protected function addFigures(?array &$bucket, array $f, array $keys): void
    {
        $bucket ??= $keys + [
            'accounts' => 0, 'billed_accounts' => 0, 'volume' => '0.000', 'water_charge' => 0, 'billing' => 0, 'collection' => 0,
            'paid_this_month' => 0, 'prev_month_payment' => 0, 'offset_payment' => 0, 'adjusted' => 0, 'balance_due' => 0,
            'owed_balance' => 0, 'credit_balance' => 0, 'owing_accounts' => 0, 'unbilled_count' => 0, 'estimated_count' => 0,
            'estimated_faulty_count' => 0, 'faulty_or_no_meter_count' => 0, 'disconnected_count' => 0,
            'unbilled_billing' => 0, 'estimated_billing' => 0,
            // The split of the two estimates: NULL for a month whose rows cannot tell them apart (never a guess).
            'estimate_no_meter_count' => $f['estimate_no_meter'] === null ? null : 0,
            'estimate_no_meter_billing' => $f['estimate_no_meter'] === null ? null : 0,
            'estimate_system_count' => $f['estimate_system'] === null ? null : 0,
            'estimate_system_billing' => $f['estimate_system'] === null ? null : 0,
        ];

        $balance = $f['balance_due'];
        $bucket['accounts']++;
        $bucket['billed_accounts'] += $f['billed'] ? 1 : 0;
        $bucket['volume'] = bcadd($bucket['volume'], $f['consume'], 3);
        $bucket['water_charge'] += (int) $f['water_charge'];
        $bucket['billing'] += $f['month_total'];
        $bucket['collection'] += $f['collection'];
        $bucket['paid_this_month'] += $f['paid_this_month'];
        $bucket['prev_month_payment'] += (int) $f['prev_month_payment'];
        $bucket['offset_payment'] += (int) $f['offset_payment'];
        $bucket['adjusted'] += $f['adjusted'];
        // The closing balance is the net Balance Due; arrears are balances above zero only (a credit is never netted).
        $bucket['balance_due'] += $balance;
        $bucket['owed_balance'] += max(0, $balance);
        $bucket['credit_balance'] += max(0, -$balance);
        $bucket['owing_accounts'] += $balance > 0 ? 1 : 0;
        $bucket['unbilled_count'] += $f['unbilled'] ? 1 : 0;
        $bucket['estimated_count'] += $f['estimated'] ? 1 : 0;
        $bucket['estimated_faulty_count'] += $f['estimated'] && $f['faulty'] ? 1 : 0;
        $bucket['faulty_or_no_meter_count'] += $f['faulty'] ? 1 : 0;
        $bucket['disconnected_count'] += $f['is_disconnected'] ? 1 : 0;
        // "Billed this month" of the billing-quality rows (Trends): the Month Total of those accounts.
        $bucket['unbilled_billing'] += $f['unbilled'] ? $f['month_total'] : 0;
        $bucket['estimated_billing'] += $f['estimated'] ? $f['month_total'] : 0;

        foreach (['estimate_no_meter', 'estimate_system'] as $kind) {
            if ($f[$kind] !== null && $bucket[$kind.'_count'] !== null) {
                $bucket[$kind.'_count'] += $f[$kind] ? 1 : 0;
                $bucket[$kind.'_billing'] += $f[$kind] ? $f['month_total'] : 0;
            }
        }
    }

    /** The figures of a preview row, in total and per group (accounts, volume, billing, paid, collection = Total Payments). */
    public static function blankPreviewFigures(): array
    {
        $blank = ['accounts' => 0, 'volume' => '0.000', 'billing' => 0, 'paid' => 0, 'collection' => 0];

        return $blank + ['segments' => array_fill_keys(array_keys(CategoryGroups::GROUPS), $blank)];
    }

    protected function addPreview(array &$p, string $segment, array $c): void
    {
        $collection = CommercialKpiService::totalPayments($c['paid_this_month'], $c['prev_month_payment'], $c['offset_payment']);

        foreach ([&$p, &$p['segments'][$segment]] as &$cell) {
            $cell['accounts']++;
            $cell['volume'] = bcadd($cell['volume'], $c['consume'], 3);
            $cell['billing'] += $c['month_total'];
            $cell['paid'] += $c['paid_this_month'];
            $cell['collection'] += $collection;
        }

        unset($cell);
    }

    protected function flush(object $s): void
    {
        if ($s->buffer !== []) {
            DB::table('com_customer_months')->insert($s->buffer);
            $s->buffer = [];
        }
    }

    protected function finish(ComUpload $upload, object $s): void
    {
        $blocked = $s->blockerCount > 0;

        if ($blocked) {
            $s->buffer = [];
            $this->purgeCustomerRows($upload->id);
        } else {
            $this->flush($s);
        }

        $period = $s->period ? Period::db($s->period) : null;

        DB::transaction(function () use ($upload, $s, $blocked, $period): void {
            if (! $blocked && $period !== null) {
                $base = ['upload_id' => $upload->id, 'region_id' => $upload->region_id, 'period_month' => $period];

                foreach ([['com_route_facts', $s->routeFacts], ['com_category_facts', $s->categoryFacts], ['com_meter_facts', $s->meterFacts]] as [$table, $facts]) {
                    foreach (array_chunk(array_values($facts), 500) as $chunk) {
                        DB::table($table)->insert(array_map(fn (array $fact) => $base + $fact, $chunk));
                    }
                }
            }

            $preview = $this->previewOf($s);

            DB::table('com_uploads')->where('id', $upload->id)->update([
                'status' => ComUpload::PENDING,
                'period_month' => $period,
                'rows_read' => $s->rows,
                'customer_count' => $s->customers,
                'route_count' => count($s->routeKeys),
                'district_count' => count($s->preview),
                'blocker_count' => $s->blockerCount,
                'warning_count' => count($s->warnings),
                'collection_partial' => $s->paymentsPartial,
                'estimates_split' => $s->estimatesSplit,
                'checks' => json_encode(['blockers' => $s->blockers, 'warnings' => array_slice($s->warnings, 0, self::MAX_LISTED)]),
                'preview' => json_encode($preview),
                'progress_note' => $blocked
                    ? 'Checked: the file cannot be published until the problems below are fixed.'
                    : 'Checked: ready to publish.',
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * The preview: per district and in total, every row of the file (its reconciliation), each counted group, the counted
     * customers together (`counted` = Private + Government), and the categories of the file that are not counted (code, name,
     * customers; never an amount).
     */
    protected function previewOf(object $s): array
    {
        $districts = [];
        $totals = ['routes' => 0] + self::blankPreviewFigures();

        foreach ($s->preview as $row) {
            $row['routes'] = count($row['routes']);
            $row['counted'] = self::countedPreview($row);
            $districts[] = $row;
            $totals['routes'] += $row['routes'];
            $this->addPreviewTotals($totals, $row);
        }

        usort($districts, fn ($a, $b) => strcmp($a['name'], $b['name']));
        $totals['counted'] = self::countedPreview($totals);

        return ['districts' => $districts, 'totals' => $totals, 'not_counted' => self::notCountedList($s->notCountedCategories)];
    }

    /** Private + Government of a preview row. */
    protected static function countedPreview(array $row): array
    {
        $out = ['accounts' => 0, 'volume' => '0.000', 'billing' => 0, 'paid' => 0, 'collection' => 0];

        foreach (CategoryGroups::countedSegments() as $segment) {
            $cell = $row['segments'][$segment] ?? null;

            if ($cell === null) {
                continue;
            }

            foreach (['accounts', 'billing', 'paid', 'collection'] as $key) {
                $out[$key] += $cell[$key];
            }

            $out['volume'] = bcadd($out['volume'], $cell['volume'], 3);
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $counts  category code => customers
     * @return list<array{code: string, label: string, mapped: bool, accounts: int}>
     */
    public static function notCountedList(array $counts): array
    {
        ksort($counts, SORT_STRING);

        return array_values(array_map(fn ($code, $count) => [
            'code' => (string) $code,
            'label' => CategoryGroups::label((string) $code),
            'mapped' => CategoryGroups::isMapped((string) $code),
            'accounts' => (int) $count,
        ], array_keys($counts), $counts));
    }

    /** The one sentence the uploader is shown: which category codes of the file are not counted, with their customers. */
    public static function notCountedSentence(array $list): string
    {
        return 'These service categories in the file are not counted, so they are left out of every figure (they still count in the file\'s own totals): '
            .implode(', ', array_map(fn (array $row) => ($row['code'] === '' ? 'blank category' : $row['label']).($row['mapped'] ? '' : ', not in the category groups')
                .' ('.number_format($row['accounts']).' '.($row['accounts'] === 1 ? 'customer' : 'customers').')', $list))
            .'. If one of them should be Private or Government, the system administrator can move it under Commercial > Category groups.';
    }

    protected function addPreviewTotals(array &$totals, array $row): void
    {
        foreach (array_merge([null], array_keys(CategoryGroups::GROUPS)) as $segment) {
            $from = $segment === null ? $row : $row['segments'][$segment];
            $to = &$totals;

            if ($segment !== null) {
                $to = &$totals['segments'][$segment];
            }

            foreach (['accounts', 'billing', 'paid', 'collection'] as $key) {
                $to[$key] += $from[$key];
            }

            $to['volume'] = bcadd($to['volume'], $from['volume'], 3);
            unset($to);
        }
    }

    // ================================================================== rebuild (after a change of the category groups)

    /**
     * Rebuilds the facts of LIVE uploads from their customer rows (php artisan commercial:rebuild-facts, and queued after every
     * change of the category groups): for each upload, inside a transaction with the upload locked, the route, category and
     * meter facts of the three groups are worked out again with the same accumulate() the upload uses, the totals are checked
     * against the upload's stored totals (customers, volume, billing, Paid This Month; a difference aborts THAT upload and says
     * which figure), and its fact rows are replaced. Voided uploads are skipped; so is a live upload whose customer rows were
     * removed by the retention (its facts keep the split they had). Idempotent. Bumps the books version of every region touched.
     * The result holds ids, periods and counts only.
     *
     * @return list<array{upload_id: int, region_id: int, period: string|null, status: string, message: string, customers: int, partial: bool}>
     */
    public function rebuildFacts(?int $uploadId = null, ?int $regionId = null): array
    {
        CategoryGroups::flush();

        $query = ComUpload::query()->orderBy('region_id')->orderBy('period_month')->orderBy('id');

        if ($uploadId !== null) {
            $query->whereKey($uploadId);
        } else {
            $query->where('status', ComUpload::LIVE);
        }

        if ($regionId !== null) {
            $query->where('region_id', $regionId);
        }

        $results = [];
        $touched = [];

        foreach ($query->get() as $upload) {
            $result = $this->rebuildOne($upload);
            $results[] = $result;

            if ($result['status'] === 'rebuilt') {
                $touched[(int) $upload->region_id] = true;
            }
        }

        foreach (array_keys($touched) as $region) {
            CommercialBooksVersion::touch($region);
        }

        if ($results !== []) {
            AuditLog::record('commercial.rebuild_facts', Permission::MODULE_COMMERCIAL, null, null, null, null, [
                'uploads' => count($results),
                'rebuilt' => count(array_filter($results, fn ($r) => $r['status'] === 'rebuilt')),
                'skipped' => count(array_filter($results, fn ($r) => $r['status'] === 'skipped')),
                'failed' => count(array_filter($results, fn ($r) => $r['status'] === 'failed')),
                'upload_ids' => array_column($results, 'upload_id'),
            ]);
        }

        return $results;
    }

    protected function rebuildOne(ComUpload $upload): array
    {
        $result = fn (string $status, string $message, int $customers = 0, bool $partial = false) => [
            'upload_id' => (int) $upload->id,
            'region_id' => (int) $upload->region_id,
            'period' => $upload->period_month ? Period::key($upload->period_month) : null,
            'status' => $status,
            'message' => $message,
            'customers' => $customers,
            'partial' => $partial,
        ];

        if (! $upload->isLive()) {
            return $result('skipped', 'Not live ('.$upload->status.'): only live uploads are rebuilt.');
        }

        if ($upload->customers_purged_at !== null) {
            return $result('skipped', 'Its customer rows were removed by the retention, so its figures keep the split they had.');
        }

        try {
            return DB::transaction(function () use ($upload, $result): array {
                $locked = ComUpload::query()->whereKey($upload->id)->lockForUpdate()->first();

                if (! $locked || ! $locked->isLive()) {
                    return $result('skipped', 'No longer live.');
                }

                $s = $this->factState();
                $s->estimatesSplit = (bool) $locked->estimates_split;
                $customers = 0;
                $paid = 0;
                $partial = false;
                $byDistrict = [];

                DB::table('com_customer_months')->where('upload_id', $locked->id)->orderBy('id')
                    ->chunk(5000, function ($rows) use ($s, &$customers, &$paid, &$partial, &$byDistrict): void {
                        foreach ($rows as $row) {
                            $category = CategoryGroups::normalise($row->service_category);
                            $customer = [
                                'district_id' => (int) $row->district_id,
                                'route_code' => (string) $row->route_code,
                                'service_category' => $category,
                                'segment' => CategoryGroups::segmentOf($category),
                                'meter_status' => (string) $row->meter_status,
                                'bill_status' => $row->bill_status === null ? null : (string) $row->bill_status,
                                'is_disconnected' => (bool) $row->is_disconnected,
                                'consume' => Volume::normalise($row->consume),
                                'water_charge' => $row->water_charge === null ? null : (int) $row->water_charge,
                                'month_total' => (int) $row->month_total,
                                'paid_this_month' => (int) $row->paid_this_month,
                                'prev_month_payment' => $row->prev_month_payment === null ? null : (int) $row->prev_month_payment,
                                'offset_payment' => $row->offset_payment === null ? null : (int) $row->offset_payment,
                                'adjusted' => (int) $row->adjusted,
                                'balance_due' => (int) $row->balance_due,
                            ];

                            $this->accumulate($s, $customer);
                            $d = $customer['district_id'];
                            $byDistrict[$d] ??= ['routes' => []] + self::blankPreviewFigures();
                            $byDistrict[$d]['routes'][$customer['route_code']] = true;
                            $this->addPreview($byDistrict[$d], $customer['segment'], $customer);

                            if (! CategoryGroups::isMapped($category)) {
                                $s->unmappedCategories[$category] = ($s->unmappedCategories[$category] ?? 0) + 1;
                            }

                            if (! CategoryGroups::isCounted($customer['segment'])) {
                                $s->notCountedCategories[$category] = ($s->notCountedCategories[$category] ?? 0) + 1;
                            }

                            $partial = $partial || $customer['prev_month_payment'] === null || $customer['offset_payment'] === null;
                            $paid += $customer['paid_this_month'];
                            $customers++;
                        }
                    });

                // The totals must be those the upload stored when its file was read.
                $stored = $locked->preview['totals'] ?? [];
                $volume = '0.000';
                $billing = 0;

                foreach ($s->categoryFacts as $fact) {
                    $volume = bcadd($volume, $fact['volume'], 3);
                    $billing += $fact['billing'];
                }

                $checks = [
                    'customers' => [(int) $locked->customer_count, $customers],
                    'volume' => [Volume::normalise($stored['volume'] ?? '0'), $volume],
                    'billing' => [(int) ($stored['billing'] ?? 0), $billing],
                    // Before Total Payments, the preview's "collection" was Paid This Month.
                    'paid this month' => [(int) ($stored['paid'] ?? $stored['collection'] ?? 0), $paid],
                ];

                foreach ($checks as $figure => [$expected, $found]) {
                    if ((string) $expected !== (string) $found) {
                        throw new RebuildMismatch('The '.$figure.' worked out from the customer rows does not equal the upload\'s stored total, so its figures were left as they were.');
                    }
                }

                $base = ['upload_id' => $locked->id, 'region_id' => $locked->region_id, 'period_month' => Period::db($locked->period_month)];

                foreach (['com_route_facts' => $s->routeFacts, 'com_category_facts' => $s->categoryFacts, 'com_meter_facts' => $s->meterFacts] as $table => $facts) {
                    DB::table($table)->where('upload_id', $locked->id)->delete();

                    foreach (array_chunk(array_values($facts), 500) as $chunk) {
                        DB::table($table)->insert(array_map(fn (array $fact) => $base + $fact, $chunk));
                    }
                }

                $names = collect($locked->preview['districts'] ?? [])->pluck('name', 'district_id')->all();
                $s->preview = [];

                foreach ($byDistrict as $d => $row) {
                    $s->preview[$d] = ['district_id' => $d, 'name' => $names[$d] ?? (string) DB::table('districts')->where('id', $d)->value('district_name')] + $row;
                }

                DB::table('com_uploads')->where('id', $locked->id)->update([
                    'collection_partial' => $partial,
                    'preview' => json_encode($this->previewOf($s)),
                    'updated_at' => now(),
                ]);

                return $result('rebuilt', $partial
                    ? 'Rebuilt. Its collection excludes prior-month and offset payments (the file was read before they were kept): upload the month again to include them.'
                    : 'Rebuilt.', $customers, $partial);
            });
        } catch (RebuildMismatch $e) {
            return $result('failed', $e->getMessage());
        }
    }

    /** An empty fact accumulator (the subset of the upload state accumulate() writes to). */
    protected function factState(): object
    {
        return new class
        {
            public array $routeFacts = [];

            public array $categoryFacts = [];

            public array $meterFacts = [];

            public array $preview = [];

            public array $unmappedCategories = [];

            /** @var array<string, int> category code => customers, for every row whose category is not counted */
            public array $notCountedCategories = [];

            /** Rows stored before 1 Dec 2026 hold ESTIMATED for both estimates: their split stays blank (NULL), never guessed. */
            public bool $estimatesSplit = false;
        };
    }

    // ================================================================== publish, void, discard

    /**
     * Makes a checked upload live, inside one transaction: the upload is re-read lockForUpdate and judged on that copy, any live
     * upload of the same region and month is voided ("replaced", its facts kept, its customer rows purged), and the new one
     * takes the month (unique region_id + live_period). One audit row for the publish and one for the replaced upload.
     */
    public function publish(User $actor, int|string $uploadId): ComUpload
    {
        $upload = $this->authorizeUpload($actor, $uploadId);

        try {
            [$published, $replaced] = DB::transaction(function () use ($actor, $upload): array {
                /** @var ComUpload $locked */
                $locked = ComUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();

                if (! $locked->canBePublished()) {
                    throw ValidationException::withMessages(['publish' => $locked->blocker_count > 0
                        ? 'This file has problems to fix before it can be published.'
                        : 'Only a checked upload can be published.']);
                }

                if ($locked->period_month->greaterThan(today()->startOfMonth())) {
                    throw ValidationException::withMessages(['publish' => 'The bill period is in the future.']);
                }

                $current = ComUpload::query()
                    ->where('region_id', $locked->region_id)
                    ->live()
                    ->whereDate('live_period', $locked->period_month)
                    ->lockForUpdate()
                    ->first();

                if ($current) {
                    $current->forceFill([
                        'status' => ComUpload::VOIDED,
                        'live_period' => null,
                        'voided_at' => now(),
                        'voided_by_user_id' => $actor->id,
                        'void_reason' => ComUpload::REPLACED_REASON,
                        'replaced_by_upload_id' => $locked->id,
                    ])->save();
                    $this->purgeCustomerRows($current->id);
                    $current->forceFill(['customers_purged_at' => now()])->save();

                    AuditLog::record('commercial.void_upload', Permission::MODULE_COMMERCIAL, ComUpload::class, $current->id, null, null, [
                        'region_id' => $current->region_id,
                        'period' => Period::key($current->period_month),
                        'reason' => ComUpload::REPLACED_REASON,
                        'replaced_by_upload_id' => $locked->id,
                    ]);
                }

                $locked->forceFill([
                    'status' => ComUpload::LIVE,
                    'live_period' => $locked->period_month,
                    'published_by_user_id' => $actor->id,
                    'published_at' => now(),
                    'progress_note' => 'Published.',
                ])->save();

                AuditLog::record('commercial.publish_upload', Permission::MODULE_COMMERCIAL, ComUpload::class, $locked->id, null, null, [
                    'region_id' => $locked->region_id,
                    'period' => Period::key($locked->period_month),
                    'customers' => $locked->customer_count,
                    'routes' => $locked->route_count,
                    'districts' => $locked->district_count,
                    'replaced_upload_id' => $current?->id,
                ]);

                return [$locked, $current];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['publish' => 'Another upload of this month was published at the same moment. Refresh the page.']);
        }

        CommercialBooksVersion::touch((int) $published->region_id);

        return $published;
    }

    /** Withdraws a live upload (a reason is required): the month then has no figures until another file is published. */
    public function void(User $actor, int|string $uploadId, string $reason): ComUpload
    {
        $upload = $this->authorizeUpload($actor, $uploadId);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say in a few words why this month is withdrawn (at most 500 characters).']);
        }

        $voided = DB::transaction(function () use ($actor, $upload, $reason): ComUpload {
            /** @var ComUpload $locked */
            $locked = ComUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isLive()) {
                throw ValidationException::withMessages(['reason' => 'Only a live upload can be withdrawn.']);
            }

            $locked->forceFill([
                'status' => ComUpload::VOIDED,
                'live_period' => null,
                'voided_at' => now(),
                'voided_by_user_id' => $actor->id,
                'void_reason' => $reason,
            ])->save();
            $this->purgeCustomerRows($locked->id);
            $locked->forceFill(['customers_purged_at' => now()])->save();

            AuditLog::record('commercial.void_upload', Permission::MODULE_COMMERCIAL, ComUpload::class, $locked->id, null, null, [
                'region_id' => $locked->region_id,
                'period' => Period::key($locked->period_month),
                'customers' => $locked->customer_count,
            ]);

            return $locked;
        });

        CommercialBooksVersion::touch((int) $voided->region_id);

        return $voided;
    }

    /** Drops a checked upload nobody wants to publish (its customer rows go; nothing was live). */
    public function discard(User $actor, int|string $uploadId): ComUpload
    {
        $upload = $this->authorizeUpload($actor, $uploadId);

        return DB::transaction(function () use ($upload): ComUpload {
            /** @var ComUpload $locked */
            $locked = ComUpload::query()->whereKey($upload->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [ComUpload::PENDING, ComUpload::FAILED], true)) {
                throw ValidationException::withMessages(['discard' => 'Only an upload that is not live can be discarded.']);
            }

            $this->discardLocked($locked);

            AuditLog::record('commercial.discard_upload', Permission::MODULE_COMMERCIAL, ComUpload::class, $locked->id, null, null, [
                'region_id' => $locked->region_id,
                'period' => $locked->period_month ? Period::key($locked->period_month) : null,
            ]);

            return $locked;
        });
    }

    // ================================================================== retention

    /**
     * Read only: which months of the region on screen are live, which months between the first and the latest are missing,
     * whether last calendar month is live yet and which live months have a partial collection (read before the payment parts
     * were kept). No deadline is invented: there is none in the module. Reach through CommercialScope::regionFor().
     *
     * @return array{region_id: int|null, live_months: list<string>, latest_month: string|null, missing_months: list<string>, last_calendar_month: string, last_calendar_month_live: bool, partial_collection_months: list<string>}
     */
    public function statusFor(User $user, int|string|null $region = null): array
    {
        $regionId = $this->scope->regionFor($user, $region);
        $lastCalendar = now()->startOfMonth()->subMonth()->format('Y-m');
        $live = $regionId ? app(FactReader::class)->liveMonths($regionId) : [];
        $months = array_keys($live);
        $missing = [];

        if ($months !== []) {
            $cursor = Period::fromKey(end($months));
            $latest = Period::fromKey($months[0]);

            while ($cursor->lt($latest)) {
                $key = $cursor->format('Y-m');

                if (! isset($live[$key])) {
                    $missing[] = $key;
                }

                $cursor = $cursor->addMonth();
            }
        }

        $partial = array_flip(app(FactReader::class)->partialUploads(array_values($live)));

        return [
            'region_id' => $regionId,
            'live_months' => $months,
            'latest_month' => $months[0] ?? null,
            'missing_months' => $missing,
            'last_calendar_month' => $lastCalendar,
            'last_calendar_month_live' => isset($live[$lastCalendar]),
            'partial_collection_months' => array_values(array_keys(array_filter($live, fn (int $id) => isset($partial[$id])))),
        ];
    }

    /**
     * The retention rules (php artisan commercial:prune-customers): customer rows of live uploads older than
     * `gwl.commercial_customer_months_keep` months (facts are kept for ever), checked uploads nobody published after
     * `gwl.commercial_pending_keep_days`, and staged files older than `gwl.commercial_staged_file_hours`.
     *
     * @return array{customer_rows: int, uploads_purged: int, discarded: int, files: int}
     */
    public function prune(): array
    {
        $keep = max(1, (int) config('gwl.commercial_customer_months_keep', 36));
        $cutoff = today()->startOfMonth()->subMonths($keep);
        $rows = 0;
        $uploads = 0;

        ComUpload::query()
            ->whereNull('customers_purged_at')
            ->whereNotNull('period_month')
            ->where('period_month', '<', Period::db($cutoff))
            ->lazyById()
            ->each(function (ComUpload $upload) use (&$rows, &$uploads): void {
                $rows += $this->purgeCustomerRows($upload->id);
                $upload->forceFill(['customers_purged_at' => now()])->save();
                $uploads++;
            });

        $discarded = 0;

        ComUpload::query()
            ->where('status', ComUpload::PENDING)
            ->where('processed_at', '<', now()->subDays(max(1, (int) config('gwl.commercial_pending_keep_days', 7))))
            ->lazyById()
            ->each(function (ComUpload $upload) use (&$discarded, &$rows): void {
                DB::transaction(function () use ($upload, &$discarded, &$rows): void {
                    $locked = ComUpload::query()->whereKey($upload->id)->lockForUpdate()->first();

                    if ($locked?->status === ComUpload::PENDING) {
                        $rows += $this->discardLocked($locked);
                        $discarded++;
                    }
                });
            });

        $files = 0;
        $disk = Storage::disk(self::DISK);
        $limit = now()->subHours(max(1, (int) config('gwl.commercial_staged_file_hours', 24)))->getTimestamp();

        foreach ($disk->files(self::FOLDER) as $file) {
            if ($disk->lastModified($file) < $limit && ! ComUpload::query()->where('stored_path', $file)->whereIn('status', [ComUpload::QUEUED, ComUpload::PROCESSING])->exists()) {
                $disk->delete($file);
                ComUpload::query()->where('stored_path', $file)->update(['stored_path' => null]);
                $files++;
            }
        }

        return ['customer_rows' => $rows, 'uploads_purged' => $uploads, 'discarded' => $discarded, 'files' => $files];
    }

    /** Deletes an upload's customer rows (plain query: the model hook refuses deletes on purpose). Returns how many. */
    protected function purgeCustomerRows(int $uploadId): int
    {
        $deleted = 0;

        do {
            $ids = DB::table('com_customer_months')->where('upload_id', $uploadId)->limit(5000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : DB::table('com_customer_months')->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());

        return $deleted;
    }

    protected function discardLocked(ComUpload $locked): int
    {
        $rows = $this->purgeCustomerRows($locked->id);

        $locked->forceFill(['status' => ComUpload::DISCARDED, 'customers_purged_at' => now(), 'progress_note' => 'Discarded.'])->save();
        $this->deleteStagedFile($locked);

        return $rows;
    }

    // ================================================================== helpers

    protected function authorizeUpload(User $actor, int|string $uploadId): ComUpload
    {
        abort_unless($this->scope->can($actor, 'commercial.upload'), 403, 'You do not have permission to change uploads.');
        abort_unless($this->scope->writesForRegion($actor), 403, 'Uploads are managed by the regional office.');

        // Another region's upload is as if it did not exist.
        $upload = $this->scope->findUpload($actor, $uploadId);
        $this->scope->authorizeRegionWrite($actor, (int) $upload->region_id);

        return $upload;
    }

    protected function deleteStagedFile(ComUpload $upload): void
    {
        if ($upload->stored_path) {
            Storage::disk(self::DISK)->delete($upload->stored_path);
            DB::table('com_uploads')->where('id', $upload->id)->update(['stored_path' => null]);
        }
    }

    protected function block(object $s, ?string $route, ?string $field, ?int $row, ?string $expected, ?string $found, string $message): void
    {
        $s->blockerCount++;

        if (count($s->blockers) < self::MAX_LISTED) {
            $s->blockers[] = compact('route', 'field', 'row', 'expected', 'found', 'message');
        }
    }

    protected function warn(object $s, string $message): void
    {
        $s->warnings[] = $message;
    }

    /** A cell of a field: its header's column, or the next filled cell up to the next header (merged cells). */
    protected function value(object $s, array $cells, string $field): mixed
    {
        if (! isset($s->ranges[$field])) {
            return null;
        }

        [$from, $to] = $s->ranges[$field];

        for ($i = $from; $i <= $to; $i++) {
            if (isset($cells[$i]) && $cells[$i] !== '') {
                return $cells[$i];
            }
        }

        return null;
    }

    protected function fieldAt(object $s, int $index): ?string
    {
        foreach ($s->ranges as $field => [$from, $to]) {
            if ($index >= $from && $index <= $to) {
                return self::HEADERS[$field];
            }
        }

        return null;
    }

    /** Account numbers are digits (12 usually, one has 13: never assume a length). */
    protected function accountNo(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = sprintf('%.0F', $value);
        }

        return is_string($value) && preg_match('/^\d{6,20}$/', trim($value)) ? trim($value) : null;
    }

    protected function text(mixed $value, int $max): ?string
    {
        if (is_float($value)) {
            $value = sprintf('%.0F', $value);
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    protected function reading(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Volume::fromFile($value);
    }

    /** A date cell -> Y-m-d; 1900-01-01 and 2000-01-01 (and blanks) mean "none" -> NULL. Excel serials and text dates read. */
    protected function date(object $s, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = match (true) {
                $value instanceof DateTimeInterface => Carbon::instance($value),
                // An Excel serial; Excel counts a 29 February 1900 that never was, so serials before 61 start a day later.
                is_int($value), is_float($value) => Carbon::create(1899, 12, (float) $value < 61 ? 31 : 30)->addDays((int) floor((float) $value)),
                default => $this->parseTextDate((string) $value),
            };
        } catch (Throwable) {
            $date = null;
        }

        if (! $date) {
            return null;
        }

        $ymd = $date->format('Y-m-d');

        return Vocabulary::isSentinelDate($ymd) ? null : (new ComUpload)->fromDateTime($date->startOfDay());
    }

    protected function parseTextDate(string $value): ?Carbon
    {
        $value = trim($value);

        foreach (['Y-m-d', 'Y-m-d H:i:s', 'd/m/Y', 'd/m/Y H:i:s', 'd-M-Y', 'd-M-y', 'd M Y', 'j/n/Y', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }

            if ($date instanceof Carbon && $date->format($format) === $value) {
                return $date;
            }
        }

        return Carbon::parse($value);
    }

    protected function looksLikeXlsx(string|false $path): bool
    {
        if (! $path || ! is_readable($path)) {
            return false;
        }

        $handle = fopen($path, 'rb');
        $signature = $handle ? fread($handle, 4) : '';

        if ($handle) {
            fclose($handle);
        }

        return $signature === "PK\x03\x04";
    }

    protected function chunkSize(): int
    {
        // 25 columns a row: stay well under every driver's placeholder limit.
        return 1000;
    }

    public static function headerKey(string $text): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($text)) ?? '';
    }
}
