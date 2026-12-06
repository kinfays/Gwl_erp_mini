<?php

namespace App\Services\Commercial;

use App\Models\ComCustomerMonth;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY place for who owes and the age of arrears (docs/23-module-commercial.md section 5.5). Customer rows are read only
 * through CommercialScope::customers() (the district reach + commercial.view_customers).
 *
 * Definitions, shown on screen with the figures:
 *  - Owed (arrears) = a balance above zero. A negative balance is a credit and is never netted off.
 *  - (a) Days since last payment, counted to the end of the bill month. Bands: paid within 30 days, 31-60, 61-90, 91-180,
 *    over 180 days, never (no Last Pay Date). A payment dated after the end of the month counts as 0 days.
 *  - (b) Months of bills owed = balance owed / the account's latest non-zero monthly bill (this month's, else the latest
 *    earlier uploaded month's). Blank when the account was never billed.
 *  - (c) Months in arrears = how many consecutive uploaded months, back from this one, the balance has been above zero. It
 *    needs history: with one uploaded month it says "needs more months", and when the run reaches the first uploaded month
 *    the true figure may be longer ("N or more").
 *  - A district's age = the balance-weighted average of (a) (accounts never paid are left out of the average and shown in
 *    their own band) and of (b), plus the owed amount in each band.
 *  - Stopped paying = paid something in the previous uploaded month and nothing this month. Disconnected and still owing =
 *    a disconnected account whose balance is above zero. Disconnected is the stored is_disconnected, from the one list
 *    Vocabulary::DISCONNECTED_STATUSES (DISC or DISN), the same test Customer growth uses.
 */
class ArrearsAgeService
{
    public const BANDS = [
        'within_30' => 'Paid within 30 days',
        '31_60' => '31 to 60 days',
        '61_90' => '61 to 90 days',
        '91_180' => '91 to 180 days',
        'over_180' => 'Over 180 days',
        'never' => 'Never paid',
    ];

    public const LISTS = [
        'all' => 'Everyone who owes',
        'top20' => 'Top 20 debtors',
        'stopped' => 'Stopped paying',
        'disconnected' => 'Disconnected and still owing',
        'arrears_1' => '1 month in arrears',
        'arrears_2' => '2 months in arrears',
        'arrears_3' => '3 months in arrears',
        'arrears_4_plus' => '4 months or more in arrears',
    ];

    /** The months-in-arrears lists: key => [months, exact]. "4 or more" is the column's own top value. */
    public const ARREARS_LISTS = [
        'arrears_1' => [1, true],
        'arrears_2' => [2, true],
        'arrears_3' => [3, true],
        'arrears_4_plus' => [4, false],
    ];

    /** An unknown list value falls back to everyone who owes. */
    public static function normaliseList(?string $list): string
    {
        return is_string($list) && array_key_exists($list, self::LISTS) ? $list : 'all';
    }

    /** Uploaded months (this one included) a list needs before it can say anything; 0 = no condition. */
    public static function monthsNeeded(string $list): int
    {
        return isset(self::ARREARS_LISTS[$list]) ? max(2, self::ARREARS_LISTS[$list][0]) : 0;
    }

    public const SORTS = ['balance_due', 'account_no', 'account_name', 'route_code', 'month_total', 'last_pay_date'];

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
    ) {}

    // ------------------------------------------------------------------ the definitions

    /** (a) days from the last payment to the end of the bill month, null = never paid. */
    public function daysSincePayment(?string $lastPayDate, CarbonInterface $month): ?int
    {
        if ($lastPayDate === null || $lastPayDate === '') {
            return null;
        }

        $days = (int) Period::month($month)->endOfMonth()->startOfDay()->diffInDays(Carbon::parse(substr($lastPayDate, 0, 10))->startOfDay(), false);

        return max(0, -$days);
    }

    public function band(?int $days): string
    {
        return match (true) {
            $days === null => 'never',
            $days <= 30 => 'within_30',
            $days <= 60 => '31_60',
            $days <= 90 => '61_90',
            $days <= 180 => '91_180',
            default => 'over_180',
        };
    }

    /** (b) balance owed / latest non-zero monthly bill (one decimal), null when there is no bill or nothing owed. */
    public function monthsOwed(int $balance, ?int $latestBill): ?float
    {
        if ($balance <= 0 || $latestBill === null || $latestBill <= 0) {
            return null;
        }

        return (float) Decimal::round(bcdiv((string) $balance, (string) $latestBill, 6), 1);
    }

    // ------------------------------------------------------------------ the debtors list

    /**
     * One page of a list of the month, with (a), (b) and (c) worked out for the rows shown.
     *
     * @return array{page: LengthAwarePaginator, rows: list<array>, upload_id: int|null, history_months: int}
     */
    public function debtors(User $user, string $month, string $segment, ?int $districtId, string $list, string $search, string $sort, string $dir, int $page, int $perPage = 25, int|string|null $region = null): array
    {
        $list = self::normaliseList($list);
        $context = $this->context($user, $month, $region);
        $needsMonths = $context['history_months'] < self::monthsNeeded($list);
        $query = $this->listQuery($user, $context, $segment, $districtId, $list, $search);

        if ($needsMonths) {
            $paginator = new LengthAwarePaginator([], 0, $perPage, 1);
        } elseif ($list === 'top20') {
            $query->orderByDesc('com_customer_months.balance_due')->orderBy('com_customer_months.account_no');
            $items = $query->limit(20)->get();
            $paginator = new LengthAwarePaginator($items, $items->count(), max(20, $items->count()), 1);
        } else {
            $sort = in_array($sort, self::SORTS, true) ? $sort : 'balance_due';
            $query->orderBy('com_customer_months.'.$sort, $dir === 'asc' ? 'asc' : 'desc')->orderBy('com_customer_months.account_no');
            $paginator = $query->paginate($perPage, ['com_customer_months.*'], 'page', max(1, $page));
        }

        return [
            'page' => $paginator,
            'rows' => $this->describe($paginator->getCollection()->all(), $context),
            'upload_id' => $context['upload_id'],
            'history_months' => $context['history_months'],
            'needs_months' => $needsMonths && $context['upload_id'] !== null,
        ];
    }

    /** Every row of a list (for the Excel export, capped by the caller), described like the screen. */
    public function exportRows(User $user, string $month, string $segment, ?int $districtId, string $list, string $search, int $cap, int|string|null $region = null): array
    {
        $list = self::normaliseList($list);
        $context = $this->context($user, $month, $region);

        if ($context['history_months'] < self::monthsNeeded($list)) {
            return ['count' => 0, 'rows' => []];
        }

        $query = $this->listQuery($user, $context, $segment, $districtId, $list, $search)
            ->orderByDesc('com_customer_months.balance_due')->orderBy('com_customer_months.account_no');
        $count = $list === 'top20' ? min(20, (clone $query)->count()) : (clone $query)->count();

        if ($count > $cap) {
            return ['count' => $count, 'rows' => []];
        }

        $rows = [];

        foreach ($query->limit($list === 'top20' ? 20 : $cap)->get()->chunk(500) as $chunk) {
            array_push($rows, ...$this->describe($chunk->all(), $context));
        }

        return ['count' => $count, 'rows' => $rows];
    }

    /** @return Builder<ComCustomerMonth> */
    protected function listQuery(User $user, array $context, string $segment, ?int $districtId, string $list, string $search): Builder
    {
        $query = $this->scope->customers($user)->where('com_customer_months.upload_id', (int) ($context['upload_id'] ?? 0));
        CategoryGroups::applyToCustomers($query, Vocabulary::segment($segment));

        if ($districtId) {
            $query->where('com_customer_months.district_id', $districtId);
        }

        match ($list) {
            'stopped' => $query
                ->whereRaw(CommercialKpiService::totalPaymentsSql().' <= 0')
                ->whereExists(fn ($sub) => $sub->from('com_customer_months as prev')
                    ->whereColumn('prev.account_no', 'com_customer_months.account_no')
                    ->where('prev.upload_id', (int) ($context['previous_upload_id'] ?? 0))
                    ->whereRaw(CommercialKpiService::totalPaymentsSql('prev').' > 0')),
            'disconnected' => $query->where('com_customer_months.is_disconnected', true)->where('com_customer_months.balance_due', '>', 0),
            'arrears_1', 'arrears_2', 'arrears_3', 'arrears_4_plus' => $this->whereArrearsRun($query, $context, ...self::ARREARS_LISTS[$list]),
            default => $query->where('com_customer_months.balance_due', '>', 0),
        };

        $search = trim($search);

        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("com_customer_months.account_no LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(com_customer_months.account_name) LIKE ? ESCAPE '!'", [mb_strtolower($like)]));
        }

        return $query;
    }

    /**
     * The SQL twin of arrearsRun() for the months-in-arrears lists: this month's balance above zero, then the previous
     * ($months - 1) uploaded months above zero too (an account missing from a month counts as not owing, as in arrearsRun());
     * an exact list also needs the next earlier uploaded month, when there is one, NOT above zero. "4 or more" has no upper
     * bound. A run that reaches the first uploaded month shows as "N or more" in the column and is listed under N.
     * The history is the same live earlier uploads of the region that context() gives describe(), so screen, totals and export agree.
     */
    protected function whereArrearsRun(Builder $query, array $context, int $months, bool $exact): Builder
    {
        $earlier = $context['earlier_upload_ids'];

        if (count($earlier) < $months - 1 || $context['history_months'] < 2) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('com_customer_months.balance_due', '>', 0);

        $owing = fn (int $uploadId) => fn ($sub) => $sub->from('com_customer_months as prev')
            ->whereColumn('prev.account_no', 'com_customer_months.account_no')
            ->where('prev.upload_id', $uploadId)
            ->where('prev.balance_due', '>', 0);

        for ($i = 0; $i < $months - 1; $i++) {
            $query->whereExists($owing($earlier[$i]));
        }

        if ($exact && isset($earlier[$months - 1])) {
            $query->whereNotExists($owing($earlier[$months - 1]));
        }

        return $query;
    }

    /**
     * (a), (b), (c) for the given rows (a page, or an export chunk): two history queries whatever the number of rows.
     *
     * @param  list<ComCustomerMonth>  $rows
     */
    protected function describe(array $rows, array $context): array
    {
        if ($rows === []) {
            return [];
        }

        $month = Period::fromKey($context['month']);
        $accounts = array_map(fn ($row) => (string) $row->account_no, $rows);
        $history = $this->history($accounts, $context);
        $out = [];

        foreach ($rows as $row) {
            $balance = (int) $row->balance_due;
            $days = $this->daysSincePayment($row->last_pay_date ? (string) $row->getRawOriginal('last_pay_date') : null, $month);
            $past = $history[(string) $row->account_no] ?? [];
            $latestBill = (int) $row->month_total > 0 ? (int) $row->month_total : ($past['latest_bill'] ?? null);

            $out[] = [
                'id' => (int) $row->id,
                'account_no' => (string) $row->account_no,
                'account_name' => (string) $row->account_name,
                'district_id' => (int) $row->district_id,
                'route_code' => (string) $row->route_code,
                'category' => (string) $row->service_category,
                'category_label' => Vocabulary::categoryLabel((string) $row->service_category),
                'status' => (string) $row->account_status,
                'status_label' => Vocabulary::statusLabel((string) $row->account_status),
                'meter_status' => (string) $row->meter_status,
                'balance' => $balance,
                'last_bill' => (int) $row->month_total,
                'paid' => $this->payments($row),
                'last_pay_date' => $row->last_pay_date ? substr((string) $row->getRawOriginal('last_pay_date'), 0, 10) : null,
                'days' => $days,
                'band' => $this->band($days),
                'months_owed' => $this->monthsOwed($balance, $latestBill),
                'months_in_arrears' => $this->arrearsRun($balance, $past['balances'] ?? [], $context),
            ];
        }

        return $out;
    }

    /**
     * The account history that (b) and (c) need, from the region's earlier LIVE uploads only.
     *
     * @param  list<string>  $accounts
     * @return array<string, array{latest_bill: int|null, balances: array<string, int>}>
     */
    protected function history(array $accounts, array $context): array
    {
        $earlier = $context['earlier_upload_ids'];

        if ($earlier === []) {
            return [];
        }

        $out = [];

        foreach (array_chunk(array_values(array_unique($accounts)), 900) as $chunk) {
            $rows = DB::table('com_customer_months')
                ->whereIn('upload_id', $earlier)
                ->whereIn('account_no', $chunk)
                ->orderByDesc('period_month')
                ->get(['account_no', 'period_month', 'month_total', 'balance_due']);

            foreach ($rows as $row) {
                $key = (string) $row->account_no;
                $out[$key] ??= ['latest_bill' => null, 'balances' => []];
                $out[$key]['balances'][Period::key(Period::month((string) $row->period_month))] = (int) $row->balance_due;

                if ($out[$key]['latest_bill'] === null && (int) $row->month_total > 0) {
                    $out[$key]['latest_bill'] = (int) $row->month_total;
                }
            }
        }

        return $out;
    }

    /**
     * (c) consecutive uploaded months back from this one with a balance above zero.
     *
     * @return array{months: int|null, at_least: bool, needs_history: bool}
     */
    protected function arrearsRun(int $balance, array $balances, array $context): array
    {
        if ($context['history_months'] < 2) {
            return ['months' => null, 'at_least' => false, 'needs_history' => true];
        }

        if ($balance <= 0) {
            return ['months' => 0, 'at_least' => false, 'needs_history' => false];
        }

        $run = 1;

        foreach ($context['earlier_months'] as $key) {
            if (($balances[$key] ?? 0) > 0) {
                $run++;

                continue;
            }

            return ['months' => $run, 'at_least' => false, 'needs_history' => false];
        }

        return ['months' => $run, 'at_least' => true, 'needs_history' => false];
    }

    /** Total Payments of one customer row (CommercialKpiService::totalPayments()). */
    protected function payments(object $row): int
    {
        return CommercialKpiService::totalPayments(
            (int) $row->paid_this_month,
            $row->prev_month_payment === null ? null : (int) $row->prev_month_payment,
            $row->offset_payment === null ? null : (int) $row->offset_payment,
        );
    }

    // ------------------------------------------------------------------ district totals

    /**
     * Per district (in the viewer's reach, optionally one district): owed, accounts owing, credits, the owed amount in each band,
     * the balance-weighted average days since payment and months of bills owed. Reads every owing account of the month once.
     */
    public function districtSummary(User $user, string $month, string $segment, ?int $districtId = null, int|string|null $region = null): array
    {
        return $this->summary($user, $month, $segment, $districtId, $region, 'district');
    }

    /**
     * The same figures per service category instead of per district (the MDAs view: who in 620, 621, 622, ... owes, and for
     * how long). Rows are labelled by CategoryGroups and kept in the company report's order.
     */
    public function categorySummary(User $user, string $month, string $segment, ?int $districtId = null, int|string|null $region = null): array
    {
        return $this->summary($user, $month, $segment, $districtId, $region, 'category');
    }

    protected function summary(User $user, string $month, string $segment, ?int $districtId, int|string|null $region, string $by): array
    {
        $context = $this->context($user, $month, $region);
        $segment = Vocabulary::segment($segment);

        if (! $context['upload_id']) {
            return ['districts' => [], 'total' => null, 'history_months' => 0];
        }

        $key = 'commercial:arrears:'.$by.':'.md5($this->scope->keyFor($user).'|'.$context['region_id'].'|'.$month.'|'.$segment.'|'.$districtId.'|'.CommercialBooksVersion::fingerprint([$context['region_id']]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), function () use ($user, $context, $segment, $districtId, $by) {
            $query = $this->scope->customers($user)->where('com_customer_months.upload_id', $context['upload_id']);
            CategoryGroups::applyToCustomers($query, $segment);

            if ($districtId) {
                $query->where('com_customer_months.district_id', $districtId);
            }

            $month = Period::fromKey($context['month']);
            $districts = $this->scope->districts($user)->pluck('district_name', 'districts.id')->all();
            $sums = [];
            $unbilledOwing = [];

            $query->toBase()
                ->select(['com_customer_months.district_id', 'com_customer_months.service_category', 'com_customer_months.account_no', 'com_customer_months.balance_due', 'com_customer_months.month_total', 'com_customer_months.last_pay_date'])
                ->orderBy('com_customer_months.id')
                ->chunk(5000, function ($rows) use (&$sums, &$unbilledOwing, $month, $by) {
                    foreach ($rows as $row) {
                        $d = $by === 'category' ? CategoryGroups::normalise($row->service_category) : (int) $row->district_id;
                        $s = &$sums[$d];
                        $s ??= ['owed' => 0, 'owing' => 0, 'credit' => 0, 'bands' => array_fill_keys(array_keys(self::BANDS), 0), 'band_accounts' => array_fill_keys(array_keys(self::BANDS), 0), 'days_weight' => '0', 'days_balance' => 0, 'months_weight' => '0', 'months_balance' => 0];
                        $balance = (int) $row->balance_due;

                        if ($balance <= 0) {
                            $s['credit'] += max(0, -$balance);
                            unset($s);

                            continue;
                        }

                        $days = $this->daysSincePayment($row->last_pay_date, $month);
                        $band = $this->band($days);
                        $s['owed'] += $balance;
                        $s['owing']++;
                        $s['bands'][$band] += $balance;
                        $s['band_accounts'][$band]++;

                        if ($days !== null) {
                            $s['days_weight'] = bcadd($s['days_weight'], bcmul((string) $days, (string) $balance), 0);
                            $s['days_balance'] += $balance;
                        }

                        if ((int) $row->month_total > 0) {
                            $s['months_weight'] = bcadd($s['months_weight'], bcmul((string) $balance, bcdiv((string) $balance, (string) $row->month_total, 6), 6), 6);
                            $s['months_balance'] += $balance;
                        } else {
                            $unbilledOwing[$d][(string) $row->account_no] = $balance;
                        }

                        unset($s);
                    }
                });

            // (b) for accounts not billed this month: their latest earlier non-zero bill.
            foreach ($unbilledOwing as $d => $accounts) {
                $history = $this->history(array_keys($accounts), $context);

                foreach ($accounts as $account => $balance) {
                    $bill = $history[$account]['latest_bill'] ?? null;

                    if ($bill) {
                        $sums[$d]['months_weight'] = bcadd($sums[$d]['months_weight'], bcmul((string) $balance, bcdiv((string) $balance, (string) $bill, 6), 6), 6);
                        $sums[$d]['months_balance'] += $balance;
                    }
                }
            }

            $rows = [];
            $total = null;

            $order = array_flip(array_keys(CategoryGroups::map()));

            foreach ($sums as $d => $s) {
                $rows[] = $by === 'category'
                    ? ['code' => (string) $d, 'segment' => CategoryGroups::segmentOf((string) $d)] + $this->summaryRow(0, CategoryGroups::label((string) $d), $s)
                    : $this->summaryRow((int) $d, $districts[$d] ?? 'District', $s);
                $total = $total === null ? $s : $this->mergeSums($total, $s);
            }

            if ($by === 'category') {
                usort($rows, fn ($a, $b) => [$order[$a['code']] ?? PHP_INT_MAX, $a['code']] <=> [$order[$b['code']] ?? PHP_INT_MAX, $b['code']]);
            } else {
                usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));
            }

            return ['districts' => $rows, 'total' => $total ? $this->summaryRow(0, 'Total', $total) : null, 'history_months' => $context['history_months']];
        });
    }

    protected function summaryRow(int $districtId, string $name, array $s): array
    {
        return [
            'district_id' => $districtId,
            'name' => $name,
            'owed' => $s['owed'],
            'owing' => $s['owing'],
            'credit' => $s['credit'],
            'bands' => $s['bands'],
            'band_accounts' => $s['band_accounts'],
            // Owing accounts with no payment in the last 90 days (91-180, over 180, never paid) and what they owe.
            'no_payment_90' => $s['band_accounts']['91_180'] + $s['band_accounts']['over_180'] + $s['band_accounts']['never'],
            'no_payment_90_owed' => $s['bands']['91_180'] + $s['bands']['over_180'] + $s['bands']['never'],
            'avg_days' => $s['days_balance'] > 0 ? (float) Decimal::round(bcdiv($s['days_weight'], (string) $s['days_balance'], 6), 0) : null,
            'avg_months_owed' => $s['months_balance'] > 0 ? (float) Decimal::round(bcdiv($s['months_weight'], (string) $s['months_balance'], 6), 1) : null,
        ];
    }

    protected function mergeSums(array $a, array $b): array
    {
        foreach (['owed', 'owing', 'credit', 'days_balance', 'months_balance'] as $key) {
            $a[$key] += $b[$key];
        }

        foreach (array_keys(self::BANDS) as $band) {
            $a['bands'][$band] += $b['bands'][$band];
            $a['band_accounts'][$band] += $b['band_accounts'][$band];
        }

        $a['days_weight'] = bcadd($a['days_weight'], $b['days_weight'], 0);
        $a['months_weight'] = bcadd($a['months_weight'], $b['months_weight'], 6);

        return $a;
    }

    /**
     * How concentrated the month's arrears are: the Total Arrears of the $n largest debtors and their share of everyone's
     * (same reach, group and district filter as the "Everyone who owes" list). Totals and a share only, never an account.
     * Used by the Commercial assistant (docs/24-agent-platform.md).
     *
     * @return array{uploaded: bool, n: int, owing: int, owed: int, top_owed: int, share: float|null}
     */
    public function topShare(User $user, string $month, string $segment, ?int $districtId, int $n, int|string|null $region = null): array
    {
        $n = max(1, $n);
        $context = $this->context($user, $month, $region);

        if (! $context['upload_id']) {
            return ['uploaded' => false, 'n' => $n, 'owing' => 0, 'owed' => 0, 'top_owed' => 0, 'share' => null];
        }

        $query = $this->listQuery($user, $context, $segment, $districtId, 'all', '');
        $owed = (int) (clone $query)->sum('com_customer_months.balance_due');
        $owing = (clone $query)->count();
        $top = (int) DB::query()->fromSub(
            (clone $query)->toBase()->select('com_customer_months.balance_due')
                ->orderByDesc('com_customer_months.balance_due')->orderBy('com_customer_months.account_no')->limit($n),
            'top_debtors'
        )->sum('balance_due');

        return [
            'uploaded' => true,
            'n' => $n,
            'owing' => $owing,
            'owed' => $owed,
            'top_owed' => $top,
            'share' => app(CommercialKpiService::class)->share($top, $owed),
        ];
    }

    // ------------------------------------------------------------------ one account

    /**
     * One account's uploaded months, inside the reach (another district's account is a 404).
     *
     * @return array{account_no: string, account_name: string, months: list<array>}
     */
    public function account(User $user, string $accountNo, string $month, int|string|null $region = null): array
    {
        $context = $this->context($user, $month, $region);
        $current = $this->scope->findCustomer($user, $accountNo, (int) ($context['upload_id'] ?? 0));
        $months = [];

        $rows = $this->scope->customers($user)
            ->where('com_customer_months.account_no', $accountNo)
            ->where('com_customer_months.region_id', $context['region_id'])
            ->orderByDesc('com_customer_months.period_month')
            ->limit(36)
            ->get();

        foreach ($rows as $row) {
            $months[] = [
                'month' => Period::key($row->period_month),
                'route_code' => (string) $row->route_code,
                'bill' => (int) $row->month_total,
                'paid' => $this->payments($row),
                'balance' => (int) $row->balance_due,
                'bill_status' => (string) $row->bill_status,
                'meter_status' => (string) $row->meter_status,
            ];
        }

        return ['account_no' => (string) $current->account_no, 'account_name' => (string) $current->account_name, 'district_id' => (int) $current->district_id, 'months' => $months];
    }

    // ------------------------------------------------------------------ context

    /**
     * The region on screen, the month's live upload, the previous one and the earlier ones (newest first).
     *
     * @return array{region_id: int|null, month: string, upload_id: int|null, previous_upload_id: int|null, earlier_upload_ids: list<int>, earlier_months: list<string>, history_months: int}
     */
    public function context(User $user, string $month, int|string|null $region = null): array
    {
        $regionId = $this->scope->regionFor($user, $region);
        $uploads = $regionId ? $this->facts->liveMonths($regionId) : [];
        $earlier = array_filter($uploads, fn (string $key) => $key < $month, ARRAY_FILTER_USE_KEY);

        return [
            'region_id' => $regionId,
            'month' => $month,
            'upload_id' => $uploads[$month] ?? null,
            'previous_upload_id' => $earlier === [] ? null : reset($earlier),
            'earlier_upload_ids' => array_values($earlier),
            'earlier_months' => array_keys($earlier),
            'history_months' => isset($uploads[$month]) ? count($earlier) + 1 : 0,
        ];
    }
}
