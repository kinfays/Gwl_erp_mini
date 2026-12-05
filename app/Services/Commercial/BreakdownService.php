<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The ONLY evaluator of the Breakdown tab of Commercial > Overview (docs/23-module-commercial.md section 15): four single-month
 * snapshots of one region (or one district inside the reach), for one group of the switch (Private | Government (MDAs) | All):
 *
 *  A. account status: where the arrears sit (grouped by the stored account_status);
 *  B. bill status: how the current bills were produced (grouped by the stored bill_status);
 *  C. consumption profile: accounts and water charge per usage band (BANDS, the one definition of the edges);
 *  D. the top 10 routes by Total Arrears (route facts through FactReader; a route is ALWAYS district + code).
 *
 * Columns of A and B: accounts, billing (Month Total), collection (Total Payments, CommercialKpiService::totalPaymentsSql()),
 * collection ratio (CommercialKpiService::collectionRatio(), null on zero billing), Total Arrears (balances above zero,
 * CommercialKpiService::totalArrearsSql()) and the closing balance (net Balance Due, credits included). Every Total row is one
 * aggregate of the same rows, and the "Other" row is the Total less the known rows, so nothing is lost.
 *
 * Customer rows are read ONLY through CommercialScope::customers() (reach, commercial.view_customers, the counted categories),
 * narrowed by CategoryGroups::applyToCustomers(), in grouped queries (never row by row). Nothing here is recalculated in Blade,
 * Livewire, JS, an export or the PDF: they print this payload (arrays and scalars only, cached by reach, region, month, group,
 * district and CommercialBooksVersion). No account name or number is in it.
 */
class BreakdownService
{
    /**
     * The consumption bands (m3 of `consume`), in order: each band is above the previous band's upper edge (lower edge
     * excluded) and up to its own (included); the last has no upper edge. The labels and the SQL come from this one list.
     */
    public const BANDS = [
        'none' => ['label' => '0 (no usage)', 'upper' => '0'],
        'up_to_5' => ['label' => 'Up to 5', 'upper' => '5'],
        '5_10' => ['label' => '5 to 10', 'upper' => '10'],
        '10_20' => ['label' => '10 to 20', 'upper' => '20'],
        '20_50' => ['label' => '20 to 50', 'upper' => '50'],
        '50_100' => ['label' => '50 to 100', 'upper' => '100'],
        '100_500' => ['label' => '100 to 500', 'upper' => '500'],
        'over_500' => ['label' => 'Over 500', 'upper' => null],
    ];

    public const OTHER_STATUS_LABEL = 'Other / blank status';

    public const OTHER_BILL_LABEL = 'Other';

    public const TOP_ROUTES = 10;

    public function __construct(
        protected CommercialScope $scope,
        protected FactReader $facts,
        protected CommercialKpiService $kpi,
    ) {}

    /**
     * The four breakdowns, or null when the region has no uploaded month at all. `$district` (if any) must be inside the reach
     * and the region on screen: anything else is a 404. Needs commercial.view AND commercial.view_customers (403).
     */
    public function build(User $user, ?string $month, string $segment, int|string|null $pickedRegion = null, ?District $district = null): ?array
    {
        abort_unless($this->scope->seesCustomers($user), 403, 'You do not have permission to see customer figures.');

        $segment = Vocabulary::segment($segment);
        $regionId = $this->scope->regionFor($user, $district?->region_id ?? $pickedRegion);

        if (! $regionId) {
            return null;
        }

        $ids = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        if ($district !== null) {
            abort_unless(in_array((int) $district->id, $ids, true), 404);
            $ids = [(int) $district->id];
        }

        $uploads = $this->facts->liveMonths($regionId);
        $month = $month !== null && isset($uploads[$month]) ? $month : (array_key_first($uploads) ?? null);

        if ($month === null) {
            return null;
        }

        $key = 'commercial:breakdown:'.md5($this->scope->keyFor($user).'|'.$regionId.'|'.$month.'|'.$segment.'|'.($district?->id ?? '').'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), fn () => $this->compose($user, $regionId, $ids, $district, $month, (int) $uploads[$month], $segment));
    }

    protected function compose(User $user, int $regionId, array $ids, ?District $district, string $month, int $uploadId, string $segment): array
    {
        $regionName = (string) Region::query()->whereKey($regionId)->value('region_name');
        $total = $this->cells((array) $this->base($user, $uploadId, $ids, $segment)->selectRaw($this->sums())->first());
        $hasCustomers = $total['accounts'] > 0;

        return [
            'region_id' => $regionId,
            'region_name' => $regionName,
            'district_id' => $district?->id,
            'place' => $district?->district_name ?? $regionName,
            'month' => $month,
            'month_label' => Period::label(Period::fromKey($month)),
            'segment' => $segment,
            'segment_label' => Vocabulary::segmentLabel($segment),
            'collection_partial' => $this->facts->partialUploads([$uploadId]) !== [],
            'has_customers' => $hasCustomers,
            'statuses' => $hasCustomers ? $this->statuses($user, $uploadId, $ids, $segment, $total) : null,
            'bills' => $hasCustomers ? $this->bills($user, $uploadId, $ids, $segment, $total) : null,
            'bands' => $hasCustomers ? $this->bands($user, $uploadId, $ids, $segment) : null,
            'routes' => $this->routes($uploadId, $ids, $segment),
        ];
    }

    // ------------------------------------------------------------------ A. account status

    protected function statuses(User $user, int $uploadId, array $ids, string $segment, array $total): array
    {
        $known = [];

        foreach ($this->base($user, $uploadId, $ids, $segment)->selectRaw('com_customer_months.account_status as status, '.$this->sums())->groupBy('com_customer_months.account_status')->get() as $row) {
            $code = strtoupper(trim((string) $row->status));

            if (isset(Vocabulary::ACCOUNT_STATUSES[$code])) {
                $known[$code] = isset($known[$code]) ? $this->plus($known[$code], $this->cells((array) $row)) : $this->cells((array) $row);
            }
        }

        $rows = [];

        foreach ($known as $code => $cells) {
            $rows[] = ['key' => $code, 'code' => $code, 'label' => Vocabulary::statusLabel($code), 'disconnected' => Vocabulary::isDisconnected($code), 'is_other' => false] + $cells;
        }

        usort($rows, fn ($a, $b) => [$b['arrears'], $a['code']] <=> [$a['arrears'], $b['code']]);

        $other = $this->minus($total, array_reduce($rows, fn ($sum, $row) => $this->plus($sum, $row), $this->zero()));

        if ($this->hasAny($other)) {
            $rows[] = ['key' => 'other', 'code' => '', 'label' => self::OTHER_STATUS_LABEL, 'disconnected' => false, 'is_other' => true] + $other;
        }

        $disconnected = array_sum(array_map(fn ($row) => $row['disconnected'] ? $row['arrears'] : 0, $rows));
        $share = $this->kpi->share($disconnected, $total['arrears']);
        $codes = implode(', ', Vocabulary::DISCONNECTED_STATUSES);

        return [
            'rows' => $this->withLabels($rows),
            'total' => $total,
            'disconnected_arrears' => $disconnected,
            'disconnected_share' => $share,
            'sentence' => $total['arrears'] > 0
                ? 'Accounts that are disconnected ('.$codes.') hold '.Format::kpi('billing', $disconnected, true).', '.Format::percent($share).' of the '.Vocabulary::TOTAL_ARREARS.'.'
                : 'No account is in arrears this month.',
            'chart' => [
                'labels' => array_column($rows, 'label'),
                'values' => array_map(fn ($row) => Money::cell($row['arrears']), $rows),
                'value_labels' => array_map(fn ($row) => Format::money1($row['arrears']), $rows),
            ],
        ];
    }

    // ------------------------------------------------------------------ B. bill status

    protected function bills(User $user, int $uploadId, array $ids, string $segment, array $total): array
    {
        $found = [];

        foreach ($this->base($user, $uploadId, $ids, $segment)->selectRaw('com_customer_months.bill_status as status, '.$this->sums())->groupBy('com_customer_months.bill_status')->get() as $row) {
            $status = (string) $row->status;

            if (isset(Vocabulary::BILL_STATUS_LABELS[$status])) {
                $found[$status] = $this->cells((array) $row);
            }
        }

        $rows = [];

        foreach (Vocabulary::BILL_STATUS_LABELS as $status => $label) {
            $rows[] = ['key' => $status, 'label' => $label, 'info' => Vocabulary::ESTIMATES[$status]['info'] ?? null, 'estimated' => Vocabulary::isEstimated($status), 'is_other' => false] + ($found[$status] ?? $this->zero());
        }

        $other = $this->minus($total, array_reduce($rows, fn ($sum, $row) => $this->plus($sum, $row), $this->zero()));

        if ($this->hasAny($other)) {
            $rows[] = ['key' => 'other', 'label' => self::OTHER_BILL_LABEL, 'info' => null, 'estimated' => false, 'is_other' => true] + $other;
        }

        $estimated = array_sum(array_map(fn ($row) => $row['estimated'] ? $row['accounts'] : 0, $rows));
        $estimatedShare = $this->kpi->share($estimated, $total['accounts']);
        $unbilled = $found[Vocabulary::BILL_UNBILLED]['arrears'] ?? 0;
        $shares = $this->shares(array_column($rows, 'accounts'), $total['accounts']);
        $slices = [];

        foreach ($rows as $i => $row) {
            if ($row['accounts'] > 0) {
                $slices[] = ['key' => $row['key'], 'label' => $row['label'], 'value' => $row['accounts'], 'text' => Format::percent($shares[$i])];
            }
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'estimated_accounts' => $estimated,
            'estimated_share' => $estimatedShare,
            'unbilled_arrears' => $unbilled,
            'sentence' => Vocabulary::ESTIMATED_LABEL.': '.number_format($estimated).' '.($estimated === 1 ? 'account' : 'accounts').' ('.Format::percent($estimatedShare).' of accounts). '
                .Format::kpi('billing', $unbilled, true).' of the '.Vocabulary::TOTAL_ARREARS.' sits on unbilled accounts.',
            'chart' => [
                'labels' => array_column($slices, 'label'),
                'values' => array_column($slices, 'value'),
                'texts' => array_column($slices, 'text'),
                'center' => number_format($total['accounts']),
                'center_caption' => 'accounts',
            ],
        ];
    }

    // ------------------------------------------------------------------ C. consumption bands

    /** The SQL CASE of BANDS (the edges are this class's own decimal constants, written as decimal literals: no floats). */
    public static function bandCase(string $column = 'com_customer_months.consume'): string
    {
        $when = [];
        $last = null;

        foreach (self::BANDS as $key => $band) {
            if ($band['upper'] === null) {
                $last = $key;

                continue;
            }

            abort_unless(preg_match('/^\d+(\.\d+)?$/', $band['upper']) === 1, 500);
            $when[] = 'WHEN '.$column.' <= '.bcadd($band['upper'], '0', 3)." THEN '".$key."'";
        }

        return 'CASE '.implode(' ', $when)." ELSE '".$last."' END";
    }

    /** The lower edge of a band (the upper edge of the band before it), null for the first. */
    public static function lowerEdge(string $key): ?string
    {
        $previous = null;

        foreach (self::BANDS as $band => $definition) {
            if ($band === $key) {
                return $previous;
            }

            $previous = $definition['upper'];
        }

        return null;
    }

    protected function bands(User $user, int $uploadId, array $ids, string $segment): array
    {
        $found = [];

        foreach ($this->base($user, $uploadId, $ids, $segment)
            ->selectRaw(self::bandCase().' as band, COUNT(*) as accounts, COALESCE(SUM(com_customer_months.water_charge), 0) as charge, COUNT(com_customer_months.water_charge) as charged')
            ->groupBy('band')->get() as $row) {
            $found[(string) $row->band] = ['accounts' => (int) $row->accounts, 'charge' => (int) $row->charge, 'charged' => (int) $row->charged];
        }

        $rows = [];

        foreach (self::BANDS as $key => $band) {
            $cells = $found[$key] ?? ['accounts' => 0, 'charge' => 0, 'charged' => 0];
            $rows[] = ['key' => $key, 'label' => $band['label']] + $cells;
        }

        $total = ['accounts' => array_sum(array_column($rows, 'accounts')), 'charge' => array_sum(array_column($rows, 'charge')), 'charged' => array_sum(array_column($rows, 'charged'))];
        $accountShares = $this->shares(array_column($rows, 'accounts'), $total['accounts']);
        $chargeShares = $this->shares(array_column($rows, 'charge'), $total['charge']);

        foreach ($rows as $i => $row) {
            $rows[$i] += ['accounts_share' => $accountShares[$i], 'charge_share' => $chargeShares[$i], 'average' => $this->average($row['charge'], $row['charged'])];
        }

        $total += ['accounts_share' => $total['accounts'] > 0 ? 100.0 : null, 'charge_share' => $total['charge'] !== 0 ? 100.0 : null, 'average' => $this->average($total['charge'], $total['charged'])];
        $top = end($rows);
        $noCharge = $total['accounts'] - $total['charged'];
        $over = self::lowerEdge($top['key']);

        return [
            'rows' => $rows,
            'total' => $total,
            'no_charge_accounts' => $noCharge,
            'no_charge_sentence' => $noCharge > 0 ? number_format($noCharge).' '.($noCharge === 1 ? 'account has' : 'accounts have').' no water charge recorded (read before it was kept): counted in Accounts, left out of the water charge columns.' : null,
            'sentence' => $top['accounts'] > 0
                ? number_format($top['accounts']).' '.($top['accounts'] === 1 ? 'account' : 'accounts').' using over '.$over.' m³ '.($top['accounts'] === 1 ? 'makes' : 'make').' up '.Format::percent($top['charge_share']).' of the water charge.'
                : 'No account used over '.$over.' m³ this month.',
            'chart' => [
                'labels' => array_column($rows, 'label'),
                'values' => array_column($rows, 'accounts'),
                'value_labels' => array_map(fn ($row) => number_format($row['accounts']), $rows),
            ],
        ];
    }

    // ------------------------------------------------------------------ D. top routes

    protected function routes(int $uploadId, array $ids, string $segment): array
    {
        $names = District::query()->whereKey($ids)->pluck('district_name', 'id')->all();
        $all = [];

        foreach ($this->facts->routeFiguresIn($uploadId, $ids, $segment) as $districtId => $routes) {
            foreach ($routes as $code => $f) {
                $all[] = [
                    'district_id' => (int) $districtId,
                    'route_code' => (string) $code,
                    'label' => trim(($names[$districtId] ?? '').' '.$code),
                    'figures' => $f,
                ];
            }
        }

        usort($all, fn ($a, $b) => [$b['figures']['owed'], $a['label']] <=> [$a['figures']['owed'], $b['label']]);
        $top = array_slice($all, 0, self::TOP_ROUTES);
        $sum = fn (array $routes) => $this->fromFigures(array_reduce($routes, fn ($carry, $route) => FactReader::add($carry, $route['figures']), FactReader::empty()));
        $topTotal = $sum($top);
        $allTotal = $sum($all);
        $share = $this->kpi->share($topTotal['arrears'], $allTotal['arrears']);
        $rows = array_map(fn ($route) => ['district_id' => $route['district_id'], 'route_code' => $route['route_code'], 'label' => $route['label']] + $this->fromFigures($route['figures']), $top);

        return [
            'rows' => $rows,
            'top_total' => $topTotal,
            'all_total' => $allTotal,
            'route_count' => count($all),
            'top_share' => $share,
            'sentence' => $all === []
                ? 'No route has figures this month.'
                : 'The top '.count($top).' of '.number_format(count($all)).' routes hold '.Format::percent($share).' of the '.Vocabulary::TOTAL_ARREARS.' of all routes.',
            'chart' => [
                'labels' => array_column($rows, 'label'),
                'values' => array_map(fn ($row) => Money::cell($row['arrears']), $rows),
                'value_labels' => array_map(fn ($row) => Format::money1($row['arrears']), $rows),
            ],
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** Customer rows of the upload, the districts and the group: through CommercialScope::customers() only. */
    protected function base(User $user, int $uploadId, array $ids, string $segment): Builder
    {
        $query = $this->scope->customers($user)
            ->where('com_customer_months.upload_id', $uploadId)
            ->whereIn('com_customer_months.district_id', $ids === [] ? [0] : $ids);
        CategoryGroups::applyToCustomers($query, $segment);

        return $query->toBase();
    }

    /** The shared columns of A and B (and the Total). */
    protected function sums(): string
    {
        return 'COUNT(*) as accounts, '
            .'COALESCE(SUM(com_customer_months.month_total), 0) as billing, '
            .'COALESCE(SUM('.CommercialKpiService::totalPaymentsSql().'), 0) as collection, '
            .'COALESCE(SUM('.CommercialKpiService::totalArrearsSql().'), 0) as arrears, '
            .'COALESCE(SUM('.CommercialKpiService::creditSql().'), 0) as credit, '
            .'COALESCE(SUM(com_customer_months.balance_due), 0) as closing';
    }

    protected function cells(array $row): array
    {
        $cells = [];

        foreach (['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'] as $key) {
            $cells[$key] = (int) ($row[$key] ?? 0);
        }

        return $cells + ['collection_ratio' => $this->kpi->collectionRatio($cells['collection'], $cells['billing'])];
    }

    /** The same columns from a route's facts (owed = Total Arrears, closing = net Balance Due). */
    protected function fromFigures(array $f): array
    {
        return $this->cells(['accounts' => $f['accounts'], 'billing' => $f['billing'], 'collection' => $f['collection'], 'arrears' => $f['owed'], 'credit' => $f['credit'], 'closing' => $f['closing']]);
    }

    protected function zero(): array
    {
        return $this->cells([]);
    }

    protected function plus(array $a, array $b): array
    {
        return $this->cells(array_map(fn ($key) => ($a[$key] ?? 0) + ($b[$key] ?? 0), array_combine(['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'], ['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'])));
    }

    protected function minus(array $a, array $b): array
    {
        return $this->cells(array_map(fn ($key) => ($a[$key] ?? 0) - ($b[$key] ?? 0), array_combine(['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'], ['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'])));
    }

    protected function hasAny(array $cells): bool
    {
        foreach (['accounts', 'billing', 'collection', 'arrears', 'credit', 'closing'] as $key) {
            if ($cells[$key] !== 0) {
                return true;
            }
        }

        return false;
    }

    /** Rows of A with the bar's value label. */
    protected function withLabels(array $rows): array
    {
        return array_map(fn ($row) => $row + ['value_label' => Format::money1($row['arrears'])], $rows);
    }

    /** Average water charge per account that has one (pesewas, rounded), null when none has. */
    protected function average(int $charge, int $charged): ?int
    {
        $ratio = Decimal::ratio($charge, $charged, 6);

        return $ratio === null ? null : (int) Decimal::round($ratio, 0);
    }

    /**
     * Each part's share of the whole in percent with one decimal, rounded so the shares add up to exactly 100.0 (largest
     * remainder, in tenths of a percent); null for every part when the whole is zero. With a negative part (never expected for
     * counts or the water charge) each share is rounded on its own instead.
     *
     * @param  list<int>  $parts
     * @return list<float|null>
     */
    public function shares(array $parts, int $whole): array
    {
        if ($whole === 0) {
            return array_fill(0, count($parts), null);
        }

        if ($whole < 0 || array_filter($parts, fn ($part) => $part < 0) !== []) {
            return array_map(fn ($part) => $this->kpi->share($part, $whole), $parts);
        }

        $tenths = [];
        $remainders = [];

        foreach ($parts as $i => $part) {
            $exact = bcdiv(bcmul((string) $part, '1000', 0), (string) $whole, 9);
            $tenths[$i] = (int) bcadd($exact, '0', 0);
            $remainders[$i] = bcsub($exact, (string) $tenths[$i], 9);
        }

        $left = 1000 - array_sum($tenths);
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => bccomp($remainders[$b], $remainders[$a], 9) ?: $a <=> $b);

        foreach (array_slice($order, 0, max(0, $left)) as $i) {
            $tenths[$i]++;
        }

        return array_map(fn ($t) => (float) ($t / 10), $tenths);
    }
}
