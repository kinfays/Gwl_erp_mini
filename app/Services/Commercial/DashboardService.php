<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The Commercial Overview's Dashboard tab (docs/23-module-commercial.md "Dashboard tab"): the ONLY place that composes the
 * figures of a report PERIOD (a range of uploaded months, From..To). It defines no figure itself: every sum, target,
 * efficiency, ratio, band, age and rank comes from CommercialKpiService, FactReader, TrendService, ArrearsAgeService and
 * RankingService. Nothing in Blade, Livewire, JavaScript or the PDF works a figure out; the PDF is drawn from this same
 * payload (CommercialExportService::dashboard()).
 *
 * What the range means:
 *  - Sales, Billing and Collection (= Total Payments) are the SUM of the uploaded months of the range.
 *  - Customers and Arrears (balances above zero; a credit is never netted) are snapshots: the To month's. Never added up.
 *  - The period's target = the monthly value x the uploaded months of the range, per year (CommercialKpiService::periodTarget());
 *    efficiency on Private, Government (MDAs) and the Total on All (All = Private + Government); blank without a target.
 *  - Arrows compare with the same number of uploaded months just before From (flows, efficiency in points), and with the
 *    last uploaded month before From (customers, arrears). Without one: "No earlier period to compare with".
 *  - A month in the range with no upload is skipped and counted ("2 months in this period have not been uploaded").
 *
 * Reach is CommercialScope's only. People who read a whole region (regional office, Head Office reading regions, super_admin)
 * may narrow to one district; a district user sees their own district and no peer figure except the ranking, which is fed
 * ONLY by RankingService::rankingPeers().
 */
class DashboardService
{
    /** How many months the monthly chart shows (ending at To), and the heat table. */
    public const CHART_MONTHS = 12;

    public const HEAT_MONTHS = 5;

    public const ICONS = [
        'customers' => 'customers.png',
        'sales' => 'sales.png',
        'billing' => 'billing.png',
        'collection' => 'collection.png',
        'arrears' => 'arrears.png',
    ];

    public function __construct(
        protected CommercialScope $scope,
        protected CommercialKpiService $kpi,
        protected FactReader $facts,
        protected TrendService $trends,
        protected RankingService $rankings,
        protected ArrearsAgeService $arrears,
    ) {}

    public static function maxMonths(): int
    {
        return max(1, (int) config('gwl.commercial_dashboard_max_months', 24));
    }

    // ------------------------------------------------------------------ the period

    /**
     * The report period from what the URL asked, never trusted: both must be uploaded months of the region on screen (a month
     * outside the viewer's reach is not in their list), else the default (the latest uploaded month alone); From after To is
     * swapped; a span longer than gwl.commercial_dashboard_max_months is cut to that many calendar months ending at To.
     *
     * @param  list<string>  $months  the region's uploaded months, newest first (CommercialKpiService::context())
     * @return array{from: string|null, to: string|null, live: list<string>, span: int, skipped: int, swapped: bool, fell_back: bool, capped: bool}
     */
    public function period(array $months, mixed $from, mixed $to): array
    {
        $result = ['from' => null, 'to' => null, 'live' => [], 'span' => 0, 'skipped' => 0, 'swapped' => false, 'fell_back' => false, 'capped' => false];

        if ($months === []) {
            return $result;
        }

        $valid = fn ($key) => is_string($key) && Period::fromKey($key) !== null && in_array($key, $months, true);

        if (! $valid($from) || ! $valid($to)) {
            $result['fell_back'] = ($from !== null && $from !== '') || ($to !== null && $to !== '');
            $from = $to = $months[0];
        }

        if ($from > $to) {
            [$from, $to] = [$to, $from];
            $result['swapped'] = true;
        }

        $earliest = Period::fromKey($to)->subMonthsNoOverflow(self::maxMonths() - 1)->format('Y-m');

        if ($from < $earliest) {
            $from = collect($months)->filter(fn ($key) => $key >= $earliest && $key <= $to)->sort()->first();
            $result['capped'] = true;
        }

        $live = collect($months)->filter(fn ($key) => $key >= $from && $key <= $to)->sort()->values()->all();
        $span = self::monthsBetween($from, $to) + 1;

        return ['from' => $from, 'to' => $to, 'live' => $live, 'span' => $span, 'skipped' => $span - count($live)] + $result;
    }

    /** "July 2026", "July to October 2026", "November 2025 to February 2026". */
    public static function periodLabel(string $from, string $to): string
    {
        $a = Period::fromKey($from);
        $b = Period::fromKey($to);

        if ($from === $to) {
            return Period::label($b);
        }

        return $a->year === $b->year ? $a->format('F').' to '.Period::label($b) : Period::label($a).' to '.Period::label($b);
    }

    /** Calendar months from `$from` to `$to` ('Y-m'), 0 for the same month. */
    public static function monthsBetween(string $from, string $to): int
    {
        $a = Period::fromKey($from);
        $b = Period::fromKey($to);

        return ($b->year - $a->year) * 12 + $b->month - $a->month;
    }

    // ------------------------------------------------------------------ the payload

    /** The cache key: the reach, region, district, period, group, whether arrears ages are shown, and the books version. */
    public function cacheKey(User $user, int $regionId, ?int $districtId, string $from, string $to, string $segment): string
    {
        return 'commercial:dashboard:'.md5(implode('|', [
            $this->scope->keyFor($user), $regionId, (int) $districtId, $from, $to, $segment,
            $this->scope->seesCustomers($user) ? 'ages' : 'no-ages',
            CommercialBooksVersion::fingerprint([$regionId]),
        ]));
    }

    /**
     * The whole Dashboard for the viewer: cards, monthly chart, groups, arrears by age, efficiency by district, heat table,
     * summary table, ranking and the words around them. `$district` must already be resolved inside the reach (the caller
     * answers 404 otherwise); it is ignored for a district user (their own district is all they read). Arrays and scalars only
     * (cached). Null when the region has no uploaded month.
     *
     * @param  array{from: string|null, to: string|null, live: list<string>, span: int, skipped: int}  $period  period()
     */
    public function build(User $user, array $period, string $segment, int|string|null $region = null, ?District $district = null): ?array
    {
        $segment = Vocabulary::segment($segment);
        $regionId = $this->scope->regionFor($user, $region);

        if (! $regionId || ! $period['to'] || $period['live'] === []) {
            return null;
        }

        $readsRegion = $this->readsRegion($user);
        $district = $readsRegion ? $district : null;
        abort_if($district && (int) $district->region_id !== $regionId, 404);

        return Cache::remember(
            $this->cacheKey($user, $regionId, $district?->id, $period['from'], $period['to'], $segment),
            max(1, (int) config('gwl.commercial_cache_seconds', 600)),
            fn () => $this->compose($user, $period, $segment, $regionId, $district, $readsRegion),
        );
    }

    /** Whether the viewer reads a whole region (regional office, Head Office reading regions, super_admin): the District select. */
    public function readsRegion(User $user): bool
    {
        return in_array($this->scope->level($user), [CommercialScope::ALL, CommercialScope::REGION, CommercialScope::HEAD_OFFICE], true);
    }

    protected function compose(User $user, array $period, string $segment, int $regionId, ?District $district, bool $readsRegion): array
    {
        $from = $period['from'];
        $to = $period['to'];
        $live = $period['live'];
        $uploads = $this->facts->liveMonths($regionId);
        $regionNames = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->pluck('districts.district_name', 'districts.id')->all();
        $names = $district ? [$district->id => $district->district_name] : $regionNames;
        $ids = array_map('intval', array_keys($names));
        $hasTargets = Vocabulary::hasTargets($segment);

        // The comparison periods: the same number of uploaded months just before From (flows), the last one (snapshots).
        $earlier = array_values(array_filter(array_keys($uploads), fn (string $key) => $key < $from));
        $previous = count($earlier) >= count($live) ? array_reverse(array_slice($earlier, 0, count($live))) : [];
        $previousSnapshot = $earlier[0] ?? null;

        $periodKpis = $this->kpi->periodKpis($regionId, $names, $live, $segment, $previous);
        $total = $periodKpis['total'];

        // Customers and arrears: the To month's (and the last uploaded month before From's), never summed over months.
        $snapshotIds = array_values(array_filter([$uploads[$to] ?? null, $previousSnapshot ? $uploads[$previousSnapshot] : null]));
        $snapshots = $this->facts->districtFiguresBySegment($snapshotIds, $ids);
        $snapshotOf = function (?string $month, ?int $districtId = null) use ($uploads, $snapshots, $ids, $segment) {
            if ($month === null) {
                return null;
            }

            $found = array_values(array_filter(array_map(fn ($id) => CommercialKpiService::pick($snapshots[$uploads[$month]][$id] ?? [], $segment), $districtId ? [$districtId] : $ids)));

            return $found === [] ? null : array_reduce($found, fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
        };
        $now = $snapshotOf($to);
        $before = $snapshotOf($previousSnapshot);

        $place = $district?->district_name ?? ($readsRegion ? null : (count($names) === 1 ? reset($names) : null));
        $regionName = (string) Region::query()->whereKey($regionId)->value('region_name');
        $previousLabel = $previous === [] ? null : self::periodLabel($previous[0], end($previous));

        $payload = [
            'region_id' => $regionId,
            'region_name' => $regionName,
            'district_id' => $district?->id,
            'place' => $place,
            'reads_region' => $readsRegion,
            'from' => $from,
            'to' => $to,
            'months' => $live,
            'period_label' => self::periodLabel($from, $to),
            'to_label' => Period::label(Period::fromKey($to)),
            'skipped' => $period['skipped'],
            'skipped_text' => $period['skipped'] > 0 ? $period['skipped'].' '.($period['skipped'] === 1 ? 'month in this period has' : 'months in this period have').' not been uploaded, so '.($period['skipped'] === 1 ? 'it is' : 'they are').' left out.' : null,
            'capped_text' => ($period['capped'] ?? false) ? 'A period is at most '.self::maxMonths().' months: it now starts in '.Period::label(Period::fromKey($from)).'.' : null,
            'segment' => $segment,
            'segment_label' => Vocabulary::segmentLabel($segment),
            'has_targets' => $hasTargets,
            'targets_set' => $periodKpis['targets_set'],
            'years' => $periodKpis['years'],
            'collection_partial' => $periodKpis['collection_partial'],
            'previous_months' => $previous,
            'previous_label' => $previousLabel,
            'previous_snapshot' => $previousSnapshot,
            'description' => 'Sales, billing and collection for '.self::periodLabel($from, $to).', '.($place ? $place : $regionName).'.',
        ];

        $payload['cards'] = $this->cards($total, $now, $before, $payload);
        $payload['chart'] = $this->monthlyChart($user, $regionId, $district?->id, $ids, $to, $segment);
        $payload['groups'] = $this->groups($regionId, $ids, $live);
        // Arrears by days since last payment: customer rows, so only for holders of commercial.view_customers (the key is
        // absent otherwise, never zeros).
        if ($this->scope->seesCustomers($user)) {
            $payload['arrears_ages'] = $this->arrearsAges($user, $to, $segment, $district?->id, $regionId, $place ?? $regionName);
        }
        // Collection efficiency of every district: people who read a whole region only (a district user never gets peers'
        // figures here; their only peer view is the ranking).
        if ($readsRegion && $hasTargets) {
            $payload['district_efficiency'] = $this->districtEfficiency($regionId, $regionNames, $live, $segment, $district?->id);
        }
        $routesOf = $district?->id ?? ($readsRegion ? null : ($ids[0] ?? null));
        $payload['heat'] = $this->heat($regionId, $routesOf, $routesOf ? [$routesOf => $names[$routesOf] ?? (string) $district?->district_name] : $regionNames, $to, $segment);
        $payload['summary'] = $routesOf
            ? $this->routeSummary($regionId, $routesOf, (string) ($names[$routesOf] ?? ''), $live, $to, $segment, $total)
            : $this->districtSummary($periodKpis, $snapshots, $uploads[$to] ?? null, $segment);
        $payload['ranking'] = $hasTargets ? $this->ranking($user, $regionId, $from, $to, $segment) : null;
        $payload['notes'] = $this->notes($payload);

        return $payload;
    }

    // ------------------------------------------------------------------ the parts

    /** The eight cards, in the screen's order (the three efficiencies only when the view has targets). */
    protected function cards(array $total, ?array $now, ?array $before, array $p): array
    {
        $noEarlier = 'No earlier period to compare with';
        $flowText = fn (?float $change) => $p['previous_label'] === null || $change === null
            ? $noEarlier
            : ($change > 0 ? 'Up ' : ($change < 0 ? 'Down ' : 'No change ')).($change == 0 ? '' : number_format(abs($change), 1).'% ').'on '.$p['previous_label'];
        $snapshotText = fn (?float $change) => $p['previous_snapshot'] === null || $change === null
            ? $noEarlier
            : 'At the end of '.Period::fromKey($p['to'])->format('F').', '.($change > 0 ? 'up ' : ($change < 0 ? 'down ' : 'no change ')).($change == 0 ? '' : number_format(abs($change), 1).'% ').'on '.Period::label(Period::fromKey($p['previous_snapshot']));

        $customersChange = $this->kpi->change($now['accounts'] ?? null, $before['accounts'] ?? null);
        $owedChange = $this->kpi->change($now['owed'] ?? null, $before['owed'] ?? null);
        $cards = [
            ['key' => 'customers', 'label' => 'Customers', 'unit' => null, 'format' => 'count', 'value' => $now['accounts'] ?? null, 'change' => $customersChange, 'change_unit' => '%', 'up_is_good' => true, 'text' => $snapshotText($customersChange), 'icon' => self::ICONS['customers']],
        ];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $values = $total['kpis'][$key];
            $cards[] = ['key' => $key, 'label' => $label.' ('.CommercialKpiService::UNITS[$key].')', 'unit' => CommercialKpiService::UNITS[$key], 'format' => $key, 'value' => $values['actual'], 'change' => $values['change'], 'change_unit' => '%', 'up_is_good' => true, 'text' => $flowText($values['change']), 'icon' => self::ICONS[$key]];
        }

        $cards[] = ['key' => 'arrears', 'label' => Vocabulary::TOTAL_ARREARS.' (GH¢)', 'unit' => 'GH¢', 'format' => 'billing', 'value' => $now['owed'] ?? null, 'change' => $owedChange, 'change_unit' => '%', 'up_is_good' => false, 'text' => $p['previous_snapshot'] === null || $owedChange === null ? $noEarlier : Vocabulary::TOTAL_ARREARS.' at the end of '.Period::fromKey($p['to'])->format('F').', '.($owedChange > 0 ? 'up ' : ($owedChange < 0 ? 'down ' : 'no change ')).($owedChange == 0 ? '' : number_format(abs($owedChange), 1).'% ').'on '.Period::label(Period::fromKey($p['previous_snapshot'])), 'icon' => self::ICONS['arrears']];

        if ($p['has_targets']) {
            foreach (CommercialKpiService::KPIS as $key => $label) {
                $values = $total['kpis'][$key];
                $target = $values['target'];
                $cards[] = [
                    'key' => $key.'_efficiency',
                    'label' => $label.' efficiency',
                    'unit' => '%',
                    'format' => 'percent',
                    'value' => $values['efficiency'],
                    'change' => $values['change_points'],
                    'change_unit' => 'pts',
                    'up_is_good' => true,
                    'tone' => $values['tone'],
                    'text' => $target === null
                        ? ($values['target_missing'] !== [] ? 'No Total target: '.collect($values['target_missing'])->map(fn ($s) => Vocabulary::shortLabel($s))->join(' and ').' target missing' : ($p['place'] ? 'No target set for this period' : 'No region target: not every district has one'))
                        : Format::compact($key, $values['measured']).' of '.Format::compact($key, $target).' target',
                    'comparison' => $p['previous_label'] === null || $values['change_points'] === null ? $noEarlier : ($values['change_points'] > 0 ? 'Up ' : ($values['change_points'] < 0 ? 'Down ' : 'No change ')).($values['change_points'] == 0 ? '' : number_format(abs($values['change_points']), 1).' pts ').'on '.$p['previous_label'],
                    'icon' => null,
                ];
            }
        }

        return $cards;
    }

    /**
     * Billing and collection by month: the CHART_MONTHS calendar months ending at To (a month with no upload is a gap, null,
     * with a note), from TrendService's series; the monthly target of each as a dashed line when the view has one.
     */
    protected function monthlyChart(User $user, int $regionId, ?int $districtId, array $ids, string $to, string $segment): array
    {
        $series = collect($this->trends->trends($user, $to, $segment, $districtId, $regionId)['series'] ?? [])->keyBy('month');
        $end = Period::fromKey($to);
        $keys = [];

        for ($i = self::CHART_MONTHS - 1; $i >= 0; $i--) {
            $keys[] = $end->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        $years = array_values(array_unique(array_map(fn ($key) => (int) substr($key, 0, 4), $keys)));
        $targets = Vocabulary::hasTargets($segment) ? $this->kpi->monthlyTargetsByYear($regionId, $ids, $years, $segment) : [];
        // Cedis for the chart (display numbers), and the same values in pesewas (`*_pesewas`) for anything that writes them out.
        $out = ['labels' => [], 'months' => $keys, 'billing' => [], 'collection' => [], 'billing_target' => [], 'collection_target' => [], 'notes' => [],
            'billing_pesewas' => [], 'collection_pesewas' => [], 'billing_target_pesewas' => [], 'collection_target_pesewas' => []];

        foreach ($keys as $key) {
            $point = $series->get($key);
            $year = (int) substr($key, 0, 4);
            $out['labels'][] = Period::fromKey($key)->format('M Y');
            $out['billing'][] = $point ? Money::cell($point['billing']) : null;
            $out['collection'][] = $point ? Money::cell($point['collection']) : null;
            $out['billing_target'][] = isset($targets[$year]['billing']) ? Money::cell($targets[$year]['billing']) : null;
            $out['collection_target'][] = isset($targets[$year]['collection']) ? Money::cell($targets[$year]['collection']) : null;
            $out['notes'][] = $point ? null : 'Not uploaded';
            $out['billing_pesewas'][] = $point ? $point['billing'] : null;
            $out['collection_pesewas'][] = $point ? $point['collection'] : null;
            $out['billing_target_pesewas'][] = $targets[$year]['billing'] ?? null;
            $out['collection_target_pesewas'][] = $targets[$year]['collection'] ?? null;
        }

        $out['has_targets'] = collect($out['billing_target'])->merge($out['collection_target'])->contains(fn ($v) => $v !== null);
        $out['target_label'] = $segment === Vocabulary::ALL ? 'Total target (Private + Government)' : 'target';
        $out['empty'] = collect($out['billing'])->filter(fn ($v) => $v !== null)->isEmpty();

        return $out;
    }

    /** Billing for the period by customer group (the counted groups: Private and Government) and how much of each was collected. */
    protected function groups(int $regionId, array $ids, array $live): array
    {
        $uploads = $this->facts->liveMonths($regionId);
        $byUpload = $this->facts->districtFiguresBySegment(array_map(fn ($key) => $uploads[$key], $live), $ids);
        $sums = [];

        foreach ($byUpload as $districts) {
            foreach ($districts as $groups) {
                foreach ($groups as $group => $figures) {
                    $sums[$group] = FactReader::add($sums[$group] ?? FactReader::empty(), $figures);
                }
            }
        }

        $all = CommercialKpiService::pick($sums, Vocabulary::ALL) ?? FactReader::empty();
        $rows = [];

        foreach (CategoryGroups::countedSegments() as $group) {
            $f = $sums[$group] ?? FactReader::empty();
            $rows[] = [
                'segment' => $group,
                'label' => Vocabulary::segmentLabel($group),
                'billing' => $f['billing'],
                'collection' => $f['collection'],
                'collection_ratio' => $this->kpi->collectionRatio($f['collection'], $f['billing']),
                'share' => $this->kpi->share($f['billing'], $all['billing']),
            ];
        }

        return ['rows' => $rows, 'billing' => $all['billing'], 'collection' => $all['collection']];
    }

    /** The owed amount in each age band of ArrearsAgeService (the only definition), To month, district or region. */
    protected function arrearsAges(User $user, string $to, string $segment, ?int $districtId, int $regionId, string $place): array
    {
        $summary = $this->arrears->districtSummary($user, $to, $segment, $districtId, $regionId);
        $total = $summary['total'];
        $rows = [];

        foreach (ArrearsAgeService::BANDS as $key => $label) {
            $owed = $total['bands'][$key] ?? 0;
            // `value_label`: the text drawn after the bar (screen and PDF), formatted here; the browser never formats a figure.
            $rows[] = ['band' => $key, 'label' => $label, 'owed' => $owed, 'accounts' => $total['band_accounts'][$key] ?? 0, 'value_label' => self::owedLabel($owed)];
        }

        return [
            'rows' => $rows,
            'owed' => $total['owed'] ?? 0,
            'caption' => $place.' at the end of '.Period::fromKey($to)->format('F Y').', '.Vocabulary::TOTAL_ARREARS.' (GH¢)'.($total ? ', '.Money::cedis($total['owed'], 0).' in total' : ''),
        ];
    }

    /** Collection efficiency for the period of every district of the region (region readers only), highest first. */
    protected function districtEfficiency(int $regionId, array $regionNames, array $live, string $segment, ?int $selected): array
    {
        $rows = [];

        foreach ($this->kpi->periodKpis($regionId, $regionNames, $live, $segment)['districts'] as $row) {
            $values = $row['kpis']['collection'];
            $rows[] = [
                'district_id' => $row['district_id'],
                'name' => $row['name'],
                'actual' => $values['measured'],
                'target' => $values['target'],
                'efficiency' => $values['efficiency'],
                'tone' => $values['tone'],
                'is_selected' => $selected !== null && $row['district_id'] === $selected,
                'value_label' => self::efficiencyLabel($values['efficiency']),
            ];
        }

        usort($rows, fn ($a, $b) => [$a['efficiency'] === null, -($a['efficiency'] ?? 0), $a['name']] <=> [$b['efficiency'] === null, -($b['efficiency'] ?? 0), $b['name']]);
        $highest = max([100.0, ...array_map(fn ($row) => (float) ($row['efficiency'] ?? 0), $rows)]);

        // The scale of the bars: at least 110% so the 100% line always shows, rounded up to the next 10.
        return ['rows' => $rows, 'axis_max' => (int) (ceil(max(110.0, $highest) / 10) * 10)];
    }

    /** The text after an arrears bar: the owed amount in GH¢ ("GH¢ 1.25M"). */
    public static function owedLabel(?int $pesewas): string
    {
        return 'GH¢ '.Format::compact('billing', $pesewas ?? 0);
    }

    /** The text after an efficiency bar: "96.6%", or "No target" when the period has none. */
    public static function efficiencyLabel(?float $efficiency): string
    {
        return $efficiency === null ? 'No target' : Format::percent($efficiency);
    }

    /**
     * Collection ratio (collection / billing) by month, the HEAT_MONTHS calendar months ending at To: rows are the districts
     * (a region reader), or the routes of one district (a district user, or a region reader who picked a district). A route is
     * ALWAYS district + code. A month with no upload is an empty cell, never 0. Bands: CommercialKpiService::RATIO_BANDS.
     *
     * @param  array<int, string>  $names  the districts of the rows (or the one district of the routes)
     */
    protected function heat(int $regionId, ?int $routesOf, array $names, string $to, string $segment): array
    {
        $uploads = $this->facts->liveMonths($regionId);
        $end = Period::fromKey($to);
        $months = [];

        for ($i = self::HEAT_MONTHS - 1; $i >= 0; $i--) {
            $months[] = $end->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        $cell = fn (?array $f, bool $uploaded) => [
            'uploaded' => $uploaded,
            'ratio' => $f ? $this->kpi->collectionRatio($f['collection'], $f['billing']) : null,
            'band' => $f ? $this->kpi->ratioBand($this->kpi->collectionRatio($f['collection'], $f['billing'])) : null,
        ];
        $rows = [];
        $totals = [];

        if ($routesOf) {
            $byMonth = [];

            foreach ($months as $key) {
                $byMonth[$key] = isset($uploads[$key]) ? $this->facts->routeFigures($uploads[$key], $routesOf, $segment) : null;
            }

            $codes = collect($byMonth)->filter()->flatMap(fn ($routes) => array_keys($routes))->map(fn ($code) => (string) $code)->unique()->sort()->values();
            $districtName = (string) reset($names);

            foreach ($codes as $code) {
                $rows[] = [
                    'key' => $routesOf.'-'.$code,
                    'district_id' => $routesOf,
                    'route_code' => $code,
                    'name' => $districtName.' '.$code,
                    'cells' => array_map(fn ($key) => $cell($byMonth[$key][$code] ?? null, $byMonth[$key] !== null), $months),
                ];
            }

            foreach ($months as $key) {
                $totals[] = $cell($byMonth[$key] === null || $byMonth[$key] === [] ? null : array_reduce($byMonth[$key], fn ($carry, $f) => FactReader::add($carry, $f), FactReader::empty()), $byMonth[$key] !== null);
            }
        } else {
            $ids = array_map('intval', array_keys($names));
            $present = array_values(array_filter(array_map(fn ($key) => $uploads[$key] ?? null, $months)));
            $figures = $this->facts->districtFigures($present, $ids, $segment);

            foreach ($names as $id => $name) {
                $rows[] = [
                    'key' => 'd'.$id,
                    'district_id' => (int) $id,
                    'route_code' => null,
                    'name' => $name,
                    'cells' => array_map(fn ($key) => $cell(isset($uploads[$key]) ? ($figures[$uploads[$key]][(int) $id] ?? null) : null, isset($uploads[$key])), $months),
                ];
            }

            foreach ($months as $key) {
                $sum = isset($uploads[$key]) && ($figures[$uploads[$key]] ?? []) !== [] ? array_reduce($figures[$uploads[$key]], fn ($carry, $f) => FactReader::add($carry, $f), FactReader::empty()) : null;
                $totals[] = $cell($sum, isset($uploads[$key]));
            }
        }

        return [
            'by' => $routesOf ? 'routes' : 'districts',
            'months' => $months,
            'labels' => array_map(fn ($key) => Period::fromKey($key)->format('M Y'), $months),
            'rows' => $rows,
            'total' => ['name' => $routesOf ? (string) reset($names).' (all routes)' : 'All districts', 'cells' => $totals],
            'bands' => array_map(fn ($band) => ['label' => $band['label']], CommercialKpiService::RATIO_BANDS),
        ];
    }

    /** The district summary (a region reader with every district): period flows and efficiency, To month customers and arrears. */
    protected function districtSummary(array $periodKpis, array $snapshots, ?int $toUpload, string $segment): array
    {
        $rows = [];
        $customers = 0;
        $owed = 0;
        $any = false;

        foreach ($periodKpis['districts'] as $row) {
            $snapshot = $toUpload ? CommercialKpiService::pick($snapshots[$toUpload][$row['district_id']] ?? [], $segment) : null;
            $any = $any || $snapshot !== null;
            $customers += $snapshot['accounts'] ?? 0;
            $owed += $snapshot['owed'] ?? 0;
            $rows[] = $this->summaryRow($row['district_id'], null, $row['name'], $snapshot, $row);
        }

        $total = $this->summaryRow(0, null, count($rows) > 1 ? 'Region total' : 'Total', $any ? ['accounts' => $customers, 'owed' => $owed] : null, $periodKpis['total']);

        return ['by' => 'districts', 'rows' => $rows, 'total' => $total, 'has_efficiency' => $periodKpis['has_targets']];
    }

    /** The routes of one district: period flows and collection ratio (routes have no targets), To month customers and arrears. */
    protected function routeSummary(int $regionId, int $districtId, string $districtName, array $live, string $to, string $segment, array $total): array
    {
        $uploads = $this->facts->liveMonths($regionId);
        $sums = [];

        foreach ($live as $key) {
            foreach ($this->facts->routeFigures($uploads[$key], $districtId, $segment) as $code => $figures) {
                $sums[(string) $code] = FactReader::add($sums[(string) $code] ?? FactReader::empty(), $figures);
            }
        }

        $atTo = isset($uploads[$to]) ? $this->facts->routeFigures($uploads[$to], $districtId, $segment) : [];
        ksort($sums, SORT_STRING);
        $rows = [];

        foreach ($sums as $code => $figures) {
            $rows[] = [
                'key' => $districtId.'-'.$code,
                'district_id' => $districtId,
                'route_code' => (string) $code,
                'name' => $districtName.' '.$code,
                'customers' => isset($atTo[$code]) ? $atTo[$code]['accounts'] : null,
                'sales' => $figures['sales'],
                'billing' => $figures['billing'],
                'collection' => $figures['collection'],
                'efficiency' => null,
                'tone' => null,
                'collection_ratio' => $this->kpi->collectionRatio($figures['collection'], $figures['billing']),
                'arrears' => isset($atTo[$code]) ? $atTo[$code]['owed'] : null,
            ];
        }

        $toTotal = $atTo === [] ? null : array_reduce($atTo, fn ($carry, $f) => FactReader::add($carry, $f), FactReader::empty());

        return [
            'by' => 'routes',
            'rows' => $rows,
            'total' => $this->summaryRow($districtId, null, $districtName.' total', $toTotal, $total),
            'has_efficiency' => false,
        ];
    }

    protected function summaryRow(int $districtId, ?string $code, string $name, ?array $snapshot, array $periodRow): array
    {
        $collection = $periodRow['kpis']['collection'];

        return [
            'key' => 'd'.$districtId,
            'district_id' => $districtId,
            'route_code' => $code,
            'name' => $name,
            'customers' => $snapshot['accounts'] ?? null,
            'sales' => $periodRow['kpis']['sales']['actual'],
            'billing' => $periodRow['kpis']['billing']['actual'],
            'collection' => $collection['actual'],
            'efficiency' => $collection['efficiency'],
            'tone' => $collection['tone'],
            'collection_ratio' => $periodRow['collection_ratio'],
            'arrears' => $snapshot['owed'] ?? null,
        ];
    }

    /**
     * "Where districts stand": collection efficiency for the period, ONLY from RankingService::rankingPeers() (its pinned
     * columns: name, actual, target, efficiency, rank, is_you). The group follows the switch (Total on All).
     */
    protected function ranking(User $user, int $regionId, string $from, string $to, string $segment): ?array
    {
        $ranking = $this->rankings->rankingPeers($user, $to, $regionId, $segment, $from === $to ? null : $from);
        $board = $ranking['kpis']['collection'] ?? null;

        if (! $board) {
            return null;
        }

        return ['group' => $ranking['group'], 'rows' => $board['rows'], 'sentence' => $board['sentence'], 'unranked' => $board['unranked']];
    }

    /** The footnotes under the cards and charts. */
    protected function notes(array $p): array
    {
        $notes = [];

        if ($p['has_targets']) {
            $notes[] = 'Efficiency is the actual for the period against the period\'s target (the monthly target x the '.count($p['months']).' uploaded '.(count($p['months']) === 1 ? 'month' : 'months').'): green from 100%, amber from 85%, red below.'
                .($p['segment'] === Vocabulary::ALL ? ' All is Private + Government, against the Total target.' : '');
        }

        $notes[] = 'Sales, billing and collection add up the uploaded months of the period; customers and arrears are at the end of '.$p['to_label'].'. Collection is Total Payments.';
        $notes[] = $p['previous_label']
            ? 'Arrows compare with '.$p['previous_label'].' (the same number of uploaded months just before), efficiency in percentage points.'
            : 'There is no earlier period of the same length to compare with yet.';

        return $notes;
    }
}
