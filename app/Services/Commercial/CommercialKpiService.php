<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The ONLY place for Commercial efficiency, month / year-to-date targets and ratios (docs/23-module-commercial.md section 2).
 *
 *  - Targets (TargetService, the only writer): ONE monthly value per district, group (Private, Government = `mda`), KPI and
 *    year. The target of ANY month of the year is that value (monthTarget()); nothing is ever divided by 12. None if blank.
 *  - Total (Private + Government) target = the sum, only when both exist (totalTarget()); otherwise blank, and the screens
 *    say which one is missing (missingTargets()). Never stored.
 *  - Year target = the monthly value x 12 (yearTarget()), per group and Total, with the same blank rules.
 *  - Efficiency = actual / that month's target x 100 (efficiency()), per group, and for Total (Private actual + Government
 *    actual) / Total target. Null on a missing or zero target. All = Private + Government, so its actual and its measured
 *    actual are the same.
 *  - Year to date = the actuals of the months of the year with a live upload, against the monthly value x the number of those
 *    months (a month never uploaded does not count against the district). Of the year's target = year to date / (value x 12).
 *  - The region monthly target is the sum of its districts' values, blank unless every district with figures that year has
 *    one (per group and for Total): regionTarget().
 *  - Collection = Total Payments (Paid This Month + Prev Month Payment + Offset Payment): totalPayments() / totalPaymentsSql().
 *  - Collection ratio = collection / billing (separate from efficiency). Every ratio is null on a zero denominator.
 *  - The groups come from CategoryGroups; only Private and Government (MDAs) are counted (countedSegments()). A Not counted
 *    category is never read (the facts through Vocabulary::applySegment(), figures split by group through pick()).
 *
 * Sales are m3 (decimal strings, bcmath); billing and collection are integer pesewas.
 */
class CommercialKpiService
{
    public const KPIS = ['sales' => 'Sales', 'billing' => 'Billing', 'collection' => 'Collection'];

    public const UNITS = ['sales' => 'm3', 'billing' => 'GH¢', 'collection' => 'GH¢'];

    /** Routes whose collection is more than this multiple of their billing are flagged "check late payments". */
    public const COLLECTION_FAR_ABOVE = 1.5;

    public function __construct(
        protected ?CommercialScope $scope = null,
        protected ?FactReader $facts = null,
        protected ?TargetService $targets = null,
    ) {
        $this->scope ??= app(CommercialScope::class);
        $this->facts ??= app(FactReader::class);
        $this->targets ??= app(TargetService::class);
    }

    // ------------------------------------------------------------------ what the viewer can choose

    /**
     * The region on screen for the viewer and its uploaded (live) months, newest first.
     *
     * @return array{region_id: int|null, region_name: string|null, months: list<string>}
     */
    public function context(User $user, int|string|null $pickedRegion = null): array
    {
        $regionId = $this->scope->regionFor($user, $pickedRegion);

        return [
            'region_id' => $regionId,
            'region_name' => $regionId ? Region::query()->whereKey($regionId)->value('region_name') : null,
            'months' => $regionId ? array_keys($this->facts->liveMonths($regionId)) : [],
        ];
    }

    /** The month asked for when it was uploaded, else the latest uploaded month (null when nothing is uploaded yet). */
    public function monthFor(array $context, ?string $asked): ?string
    {
        return in_array($asked, $context['months'], true) ? $asked : ($context['months'][0] ?? null);
    }

    // ------------------------------------------------------------------ the overview / districts table

    /**
     * Every district the viewer reaches in the region on screen, for one month and segment: actuals, targets, efficiency
     * (Private only), year to date, last month and the collection ratio, plus the region (or own-district) total.
     */
    public function overview(User $user, string $month, string $segment, int|string|null $pickedRegion = null): array
    {
        $segment = Vocabulary::segment($segment);
        $regionId = $this->scope->regionFor($user, $pickedRegion);

        if (! $regionId) {
            return ['region_id' => null, 'month' => $month, 'segment' => $segment, 'has_targets' => false, 'districts' => [], 'total' => null, 'previous_month' => null, 'ytd_months' => 0];
        }

        return $this->cached('overview', $user, $regionId, [$month, $segment], function () use ($user, $regionId, $month, $segment) {
            $districts = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->get(['districts.id', 'districts.district_name']);

            return $this->build($regionId, $districts->pluck('district_name', 'id')->all(), $month, $segment);
        });
    }

    /**
     * One district: the overview row, the month-by-month series of the year (actual against target), the routes table and
     * the routes needing attention.
     */
    public function district(User $user, District $district, string $month, string $segment): array
    {
        $segment = Vocabulary::segment($segment);
        abort_unless($this->scope->districts($user)->whereKey($district->id)->exists(), 404);
        $regionId = (int) $district->region_id;

        return $this->cached('district:'.$district->id, $user, $regionId, [$month, $segment], function () use ($district, $regionId, $month, $segment) {
            $payload = $this->build($regionId, [$district->id => $district->district_name], $month, $segment);
            $row = $payload['districts'][0] ?? null;
            $uploads = $this->facts->liveMonths($regionId);
            $year = (int) substr($month, 0, 4);
            $stored = $this->targets->forYear([$district->id], $year)[$district->id];
            $hasTargets = Vocabulary::hasTargets($segment);
            $monthly = [];

            foreach (array_keys(self::KPIS) as $kpi) {
                $monthly[$kpi] = $hasTargets ? $this->segmentTarget($stored, $segment, $kpi) : null;
            }

            $series = [];

            for ($m = 1; $m <= 12; $m++) {
                $key = sprintf('%04d-%02d', $year, $m);
                $uploadId = $uploads[$key] ?? null;
                $bySegment = $uploadId ? ($this->facts->districtFiguresBySegment([$uploadId], [$district->id])[$uploadId][$district->id] ?? []) : [];
                $figures = self::pick($bySegment, $segment);
                $measured = $hasTargets ? self::pick($bySegment, self::measuredSegment($segment)) : null;
                $point = ['month' => $key, 'uploaded' => $uploadId !== null];

                foreach (array_keys(self::KPIS) as $kpi) {
                    $point[$kpi] = $figures ? $figures[$kpi] : null;
                    // What the target is measured against (Private + Government on the All view) and the flat monthly target.
                    $point[$kpi.'_measured'] = $measured ? $measured[$kpi] : null;
                    $point[$kpi.'_target'] = $monthly[$kpi];
                }

                $series[] = $point;
            }

            $routes = [];
            $attention = [];
            $uploadId = $uploads[$month] ?? null;

            if ($uploadId && $row) {
                $districtBilling = $row['figures']['billing'] ?? 0;

                foreach ($this->facts->routeFigures($uploadId, $district->id, $segment) as $code => $figures) {
                    $ratio = $this->collectionRatio($figures['collection'], $figures['billing']);
                    $routes[] = [
                        'route_code' => (string) $code,
                        'figures' => $figures,
                        'collection_ratio' => $ratio,
                        'share' => $this->share($figures['billing'], $districtBilling),
                    ];
                }

                $attention = $this->routesNeedingAttention($routes);
            }

            return $payload + [
                'series' => $series,
                'routes' => $routes,
                'attention' => $attention,
                'breakdown' => $uploadId ? $this->buildBreakdown($uploadId, [$district->id]) : null,
            ];
        });
    }

    /**
     * The category breakdown of the region on screen (every district the viewer reaches in it) for one month, laid out like the
     * company's "Revenue Summary Report By Category - With Grouping": PRIVATE and MDAs blocks (the counted groups), a row per
     * category with customers, then a block total and the REPORT TOTAL (Private + Government). Null when the month was not
     * uploaded. `$districtId` narrows it to one district, resolved inside the viewer's reach (404 outside).
     */
    public function breakdown(User $user, string $month, int|string|null $pickedRegion = null, ?int $districtId = null): ?array
    {
        $regionId = $this->scope->regionFor($user, $pickedRegion);

        if (! $regionId) {
            return null;
        }

        $ids = $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->pluck('districts.id')->map(fn ($id) => (int) $id)->all();

        if ($districtId !== null) {
            // One district, only inside the reach and the region on screen: anything else is as if it did not exist.
            abort_unless(in_array($districtId, $ids, true), 404);
            $ids = [$districtId];
        }

        return $this->cached('breakdown', $user, $regionId, [$month, (string) $districtId], function () use ($regionId, $month, $ids) {
            $uploadId = $this->facts->liveMonths($regionId)[$month] ?? null;

            return ['value' => $uploadId && $ids !== [] ? $this->buildBreakdown($uploadId, $ids) : null];
        })['value'];
    }

    /**
     * @param  list<int>  $districtIds  already inside the viewer's reach
     * @return array{blocks: list<array{segment: string, label: string, has_targets: bool, rows: list<array>, total: array}>, total: array, unmapped: int}
     */
    protected function buildBreakdown(int $uploadId, array $districtIds): array
    {
        $byGroup = $this->facts->categoryFiguresByGroup($uploadId, $districtIds);
        $order = array_flip(array_keys(CategoryGroups::map()));
        $blocks = [];
        $all = FactReader::empty();
        $unmapped = 0;

        foreach (CategoryGroups::countedSegments() as $segment) {
            $label = CategoryGroups::groupLabel($segment);
            $rows = [];
            $sum = FactReader::empty();

            foreach ($byGroup[$segment] ?? [] as $code => $figures) {
                if ($figures['accounts'] <= 0) {
                    continue;
                }

                $mapped = CategoryGroups::isMapped($code);
                $unmapped += $mapped ? 0 : $figures['accounts'];
                $rows[] = ['code' => (string) $code, 'label' => CategoryGroups::label((string) $code), 'mapped' => $mapped, 'sort' => $order[(string) $code] ?? PHP_INT_MAX] + $this->breakdownCells($figures);
                $sum = FactReader::add($sum, $figures);
            }

            usort($rows, fn ($a, $b) => [$a['sort'], $a['code']] <=> [$b['sort'], $b['code']]);
            $all = FactReader::add($all, $sum);
            $blocks[] = ['segment' => $segment, 'label' => $label, 'has_targets' => Vocabulary::hasTargets($segment), 'rows' => $rows, 'total' => $this->breakdownCells($sum)];
        }

        return ['blocks' => $blocks, 'total' => $this->breakdownCells($all), 'unmapped' => $unmapped];
    }

    /** The columns of one breakdown line. */
    protected function breakdownCells(array $f): array
    {
        return [
            'accounts' => $f['accounts'],
            'sales' => $f['sales'],
            'billing' => $f['billing'],
            'collection' => $f['collection'],
            'paid' => $f['paid'],
            'prev_month_payment' => $f['prev_month_payment'],
            'offset_payment' => $f['offset_payment'],
            'adjusted' => $f['adjusted'],
            'collection_ratio' => $this->collectionRatio($f['collection'], $f['billing']),
            'owed' => $f['owed'],
            'closing' => $f['closing'],
        ];
    }

    /**
     * The three KPI figures of every district of a region, for the rankings (one group: Private, Government or Total = `all`,
     * one month). Fed ONLY to RankingService::rankingPeers(), which keeps name, actual, target, efficiency and rank and drops
     * everything else.
     *
     * @param  array<int, string>  $districtNames  district id => name (CommercialScope::peerDistricts())
     */
    public function peerKpis(int $regionId, array $districtNames, string $month, string $segment = Vocabulary::PRIVATE): array
    {
        $segment = in_array($segment, [Vocabulary::PRIVATE, Vocabulary::MDA, Vocabulary::ALL], true) ? $segment : Vocabulary::PRIVATE;

        return $this->cachedRegion('peers', $regionId, [$month, $segment, implode(',', array_keys($districtNames))], fn () => $this->build($regionId, $districtNames, $month, $segment));
    }

    /**
     * peerKpis() over a period of uploaded months (periodKpis()), for RankingService::rankingPeers() with a `from` (the
     * Dashboard's "Where districts stand"). Fed ONLY to it, which keeps the same pinned columns.
     *
     * @param  array<int, string>  $districtNames  district id => name (CommercialScope::peerDistricts())
     * @param  list<string>  $months  live month keys of the period
     */
    public function peerPeriodKpis(int $regionId, array $districtNames, array $months, string $segment = Vocabulary::PRIVATE): array
    {
        $segment = in_array($segment, [Vocabulary::PRIVATE, Vocabulary::MDA, Vocabulary::ALL], true) ? $segment : Vocabulary::PRIVATE;

        return $this->cachedRegion('peers-period', $regionId, [implode(',', $months), $segment, implode(',', array_keys($districtNames))], fn () => $this->periodKpis($regionId, $districtNames, $months, $segment));
    }

    /**
     * The Districts page: for each KPI, every district of the viewer's reach in the region with Private | Government | Total
     * (actual, monthly target, efficiency), plus the region total. Total is always Private + Government.
     *
     * @return array{month: string, kpis: array<string, list<array{district_id: int, name: string, is_total: bool, has_figures: bool, cells: array<string, array>}>>, collection_ratio: list<array>}|null
     */
    public function groupGrid(User $user, string $month, int|string|null $pickedRegion = null): ?array
    {
        $payloads = [];

        foreach ([Vocabulary::PRIVATE, Vocabulary::MDA, Vocabulary::ALL] as $segment) {
            $payloads[$segment] = $this->overview($user, $month, $segment, $pickedRegion);
        }

        if ($payloads[Vocabulary::PRIVATE]['districts'] === []) {
            return null;
        }

        $cell = fn (array $values, bool $total) => [
            'actual' => $total ? $values['measured'] : $values['actual'],
            'target' => $values['target'],
            'year_target' => $values['year_target'],
            'efficiency' => $values['efficiency'],
            'tone' => $values['tone'],
            'missing' => $values['target_missing'],
        ];
        $kpis = [];
        $ratios = [];

        foreach (array_keys(self::KPIS) as $kpi) {
            $rows = [];
            $sets = array_map(fn ($p) => array_merge($p['districts'], [$p['total'] + ['is_total' => true]]), $payloads);

            foreach ($sets[Vocabulary::PRIVATE] as $i => $row) {
                $isTotal = $row['is_total'] ?? false;
                $mda = $sets[Vocabulary::MDA][$i];
                $all = $sets[Vocabulary::ALL][$i];
                $rows[] = [
                    'district_id' => $row['district_id'],
                    'name' => $isTotal ? (count($payloads[Vocabulary::PRIVATE]['districts']) > 1 ? 'Region total' : 'Total') : $row['name'],
                    'is_total' => $isTotal,
                    'has_figures' => $row['has_figures'] || $mda['has_figures'],
                    'cells' => [
                        Vocabulary::PRIVATE => $cell($row['kpis'][$kpi], false),
                        Vocabulary::MDA => $cell($mda['kpis'][$kpi], false),
                        Vocabulary::ALL => $cell($all['kpis'][$kpi], true),
                    ],
                ];

                if ($kpi === 'sales') {
                    $ratios[] = [
                        'district_id' => $row['district_id'],
                        'name' => $rows[array_key_last($rows)]['name'],
                        'is_total' => $isTotal,
                        Vocabulary::PRIVATE => $row['collection_ratio'],
                        Vocabulary::MDA => $mda['collection_ratio'],
                        Vocabulary::ALL => $all['measured_collection_ratio'],
                    ];
                }
            }

            $kpis[$kpi] = $rows;
        }

        return [
            'month' => $month,
            'ytd_months' => $payloads[Vocabulary::PRIVATE]['ytd_months'],
            'collection_partial' => $payloads[Vocabulary::ALL]['collection_partial'],
            'kpis' => $kpis,
            'collection_ratio' => $ratios,
        ];
    }

    /**
     * The total of a set of districts already inside the viewer's reach (Trends: every district or one), for one month and
     * view: the KPI values of build()'s total row (month and year-to-date efficiency, share of the year's target), and
     * whether targets were set. The caller caches it.
     *
     * @param  array<int, string>  $districtNames
     * @return array{has_targets: bool, targets_set: bool, year: int, ytd_months: int, kpis: array<string, array>}
     */
    public function totalFor(int $regionId, array $districtNames, string $month, string $segment): array
    {
        $payload = $this->build($regionId, $districtNames, $month, Vocabulary::segment($segment));

        return [
            'has_targets' => $payload['has_targets'],
            'targets_set' => $payload['targets_set'],
            'year' => $payload['year'],
            'ytd_months' => $payload['ytd_months'],
            'kpis' => $payload['total']['kpis'],
        ];
    }

    // ------------------------------------------------------------------ a period of uploaded months (from..to)

    /**
     * The live (uploaded) months of a region from `$from` to `$to` (both 'Y-m', inclusive), oldest first. A month in between
     * that was never uploaded is not in the list (it never counts against anyone, as for year to date).
     *
     * @return list<string>
     */
    public function liveMonthsBetween(int $regionId, string $from, string $to): array
    {
        $keys = array_filter(array_keys($this->facts->liveMonths($regionId)), fn (string $key) => $key >= $from && $key <= $to);
        sort($keys, SORT_STRING);

        return array_values($keys);
    }

    /**
     * The KPIs of a set of districts (already inside the viewer's reach) over a period of uploaded months: the flows (sales,
     * billing, collection) are the SUM of the months, the target is the monthly value x the number of those months in each
     * year (periodTarget(): year to date is the special case January..month), and efficiency is the summed measured actual /
     * that target. `$previous` is the comparison period (the same number of uploaded months just before; [] = none): its
     * actuals and efficiency give the change (percent) and the efficiency change (percentage points).
     *
     * The Dashboard (DashboardService, the only composer of the page) and the period ranking (RankingService::rankingPeers()
     * with a `from`) both read it; the rows carry the same KPI keys as build() (actual, measured, target, efficiency, ...).
     *
     * @param  array<int, string>  $districtNames  district id => name
     * @param  list<string>  $months  live month keys of the period
     * @param  list<string>  $previous  live month keys of the comparison period
     */
    public function periodKpis(int $regionId, array $districtNames, array $months, string $segment, array $previous = []): array
    {
        $segment = Vocabulary::segment($segment);
        $uploads = $this->facts->liveMonths($regionId);
        $months = array_values(array_filter($months, fn ($key) => isset($uploads[$key])));
        $previous = array_values(array_filter($previous, fn ($key) => isset($uploads[$key])));
        $hasTargets = Vocabulary::hasTargets($segment);
        $measuredSegment = self::measuredSegment($segment);
        $ids = array_map('intval', array_keys($districtNames));
        $byYear = self::monthsByYear($months);
        $previousByYear = self::monthsByYear($previous);
        $years = array_values(array_unique(array_merge(array_keys($byYear), array_keys($previousByYear))));
        $stored = [];

        foreach ($hasTargets ? $years : [] as $year) {
            $stored[$year] = $this->targets->forYear($ids, $year);
        }

        $idsOf = fn (array $keys) => array_map(fn ($key) => $uploads[$key], $keys);
        $bySegment = $this->facts->districtFiguresBySegment(array_values(array_unique(array_merge($idsOf($months), $idsOf($previous)))), $ids);

        // [district][year] => figures split by group, for the period and for the comparison period.
        $sumOf = function (array $keys) use ($ids, $uploads, $bySegment) {
            $out = array_fill_keys($ids, []);

            foreach ($keys as $key) {
                $year = (int) substr($key, 0, 4);

                foreach ($ids as $id) {
                    foreach ($bySegment[$uploads[$key]][$id] ?? [] as $group => $figures) {
                        $out[$id][$year][$group] = FactReader::add($out[$id][$year][$group] ?? FactReader::empty(), $figures);
                    }
                }
            }

            return $out;
        };
        $now = $sumOf($months);
        $before = $sumOf($previous);

        // One district's (or the total's) figures of a view, over every year of a period (null when it has none).
        $over = function (array $perYear, string $which) {
            $found = array_values(array_filter(array_map(fn ($groups) => self::pick($groups, $which), $perYear)));

            return $found === [] ? null : array_reduce($found, fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
        };

        $rows = [];

        foreach ($districtNames as $districtId => $name) {
            $id = (int) $districtId;
            $targets = [];
            $previousTargets = [];
            $missing = [];

            foreach (array_keys(self::KPIS) as $kpi) {
                $monthly = [];
                $missing[$kpi] = [];

                foreach ($years as $year) {
                    $monthly[$year] = $hasTargets ? $this->segmentTarget($stored[$year][$id], $segment, $kpi) : null;

                    if ($hasTargets && $segment === Vocabulary::ALL && isset($byYear[$year])) {
                        $missing[$kpi] = array_values(array_unique(array_merge($missing[$kpi], $this->missingTargets($stored[$year][$id], $kpi))));
                    }
                }

                $targets[$kpi] = $hasTargets ? $this->periodTarget($kpi, $monthly, $byYear) : null;
                $previousTargets[$kpi] = $hasTargets ? $this->periodTarget($kpi, $monthly, $previousByYear) : null;
            }

            $rows[] = $this->periodRow($id, $name, [
                'shown' => $over($now[$id], $segment),
                'measured' => $hasTargets ? $over($now[$id], $measuredSegment) : null,
                'previous' => $previous === [] ? null : $over($before[$id], $segment),
                'previous_measured' => $hasTargets && $previous !== [] ? $over($before[$id], $measuredSegment) : null,
                'by_year' => $now[$id],
                'previous_by_year' => $before[$id],
            ], $targets, $previousTargets, $missing, $previous !== []);
        }

        // The total: the sum of the districts; its target is the region's (regionTarget(), per year: blank unless every
        // district with figures in the period's months of that year has one), x the months of that year.
        $sumRows = function (string $key) use ($rows) {
            $set = array_values(array_filter(array_column(array_column($rows, 'parts'), $key)));

            return $set === [] ? null : array_reduce($set, fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
        };
        $regionTargets = [];
        $regionPrevious = [];

        foreach (array_keys(self::KPIS) as $kpi) {
            $monthly = [];
            $monthlyPrevious = [];

            foreach ($years as $year) {
                $counting = fn (string $key) => array_values(array_map(fn ($row) => $row['district_id'], array_filter($rows, fn ($row) => self::pick($row['parts'][$key][$year] ?? [], $measuredSegment) !== null)));
                $inPeriod = $counting('by_year');
                $inPrevious = $counting('previous_by_year');
                $monthly[$year] = $hasTargets ? $this->regionTarget($kpi, $segment, $stored[$year], $inPeriod !== [] ? $inPeriod : $ids) : null;
                $monthlyPrevious[$year] = $hasTargets ? $this->regionTarget($kpi, $segment, $stored[$year], $inPrevious !== [] ? $inPrevious : $ids) : null;
            }

            $regionTargets[$kpi] = $hasTargets ? $this->periodTarget($kpi, $monthly, $byYear) : null;
            $regionPrevious[$kpi] = $hasTargets ? $this->periodTarget($kpi, $monthlyPrevious, $previousByYear) : null;
        }

        $total = $this->periodRow(0, count($districtNames) === 1 ? (string) reset($districtNames) : 'Total', [
            'shown' => $sumRows('shown'),
            'measured' => $hasTargets ? $sumRows('measured') : null,
            'previous' => $previous === [] ? null : $sumRows('previous'),
            'previous_measured' => $hasTargets && $previous !== [] ? $sumRows('previous_measured') : null,
        ], $regionTargets, $regionPrevious, array_fill_keys(array_keys(self::KPIS), []), $previous !== []);

        foreach ($rows as &$row) {
            unset($row['parts']);
        }
        unset($row, $total['parts']);

        return [
            'region_id' => $regionId,
            'segment' => $segment,
            'months' => $months,
            'previous_months' => $previous,
            'has_targets' => $hasTargets,
            'years' => array_keys($byYear),
            'targets_set' => $hasTargets && collect($stored)->only(array_keys($byYear))->contains(fn ($districts) => collect($districts)->contains(fn ($groups) => collect($segment === Vocabulary::ALL ? TargetService::SEGMENTS : [$segment])
                ->contains(fn ($group) => collect($groups[$group] ?? [])->contains(fn ($value) => $value !== null)))),
            'collection_partial' => $this->facts->partialUploads(array_map(fn ($key) => $uploads[$key], $months)) !== [],
            'districts' => $rows,
            'total' => $total,
        ];
    }

    /**
     * The monthly target of a view for each KPI and year: one district's own value (segmentTarget()), or for several
     * districts the region's (regionTarget(), counting the districts with figures that year). For the Dashboard's monthly
     * chart, whose dashed target line may cross into another year.
     *
     * @param  list<int>  $districtIds  already inside the viewer's reach
     * @param  list<int>  $years
     * @return array<int, array<string, string|int|null>> [year][kpi]
     */
    public function monthlyTargetsByYear(int $regionId, array $districtIds, array $years, string $segment): array
    {
        $segment = Vocabulary::segment($segment);
        $out = [];

        foreach ($years as $year) {
            $out[$year] = array_fill_keys(array_keys(self::KPIS), null);

            if (! Vocabulary::hasTargets($segment) || $districtIds === []) {
                continue;
            }

            $stored = $this->targets->forYear($districtIds, $year);
            $uploadIds = array_values(array_filter($this->facts->liveMonths($regionId), fn (int $id, string $key) => str_starts_with($key, $year.'-'), ARRAY_FILTER_USE_BOTH));
            $withFigures = [];

            foreach ($this->facts->districtFiguresBySegment($uploadIds, $districtIds) as $districts) {
                foreach ($districts as $id => $groups) {
                    if (self::pick($groups, self::measuredSegment($segment)) !== null) {
                        $withFigures[(int) $id] = true;
                    }
                }
            }

            foreach (array_keys(self::KPIS) as $kpi) {
                $out[$year][$kpi] = count($districtIds) === 1
                    ? $this->segmentTarget($stored[$districtIds[0]], $segment, $kpi)
                    : $this->regionTarget($kpi, $segment, $stored, $withFigures !== [] ? array_keys($withFigures) : $districtIds);
            }
        }

        return $out;
    }

    /** @param list<string> $months 'Y-m' keys -> [year => how many] */
    public static function monthsByYear(array $months): array
    {
        $out = [];

        foreach ($months as $key) {
            $year = (int) substr($key, 0, 4);
            $out[$year] = ($out[$year] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * One district (or total) row of a period: actual (sum of the months), measured actual, the period's target, efficiency,
     * the comparison period's actual and efficiency, and the changes.
     */
    protected function periodRow(int $districtId, string $name, array $parts, array $targets, array $previousTargets, array $missing, bool $compares): array
    {
        $figures = $parts['shown'];
        $previous = $parts['previous'];
        $kpis = [];

        foreach (array_keys(self::KPIS) as $kpi) {
            $actual = $figures[$kpi] ?? null;
            $measured = $parts['measured'] !== null ? ($parts['measured'][$kpi] ?? null) : null;
            $efficiency = $this->efficiency($measured, $targets[$kpi]);
            $previousMeasured = $parts['previous_measured'] !== null ? ($parts['previous_measured'][$kpi] ?? null) : null;
            $previousEfficiency = $compares ? $this->efficiency($previousMeasured, $previousTargets[$kpi]) : null;

            $kpis[$kpi] = [
                'actual' => $actual,
                'measured' => $measured,
                'target' => $targets[$kpi],
                'target_missing' => $missing[$kpi] ?? [],
                'efficiency' => $efficiency,
                'tone' => $this->tone($efficiency),
                'previous' => $compares ? ($previous[$kpi] ?? null) : null,
                'change' => $compares ? $this->change($actual, $previous[$kpi] ?? null) : null,
                'previous_efficiency' => $previousEfficiency,
                'change_points' => $this->points($efficiency, $previousEfficiency),
            ];
        }

        return [
            'district_id' => $districtId,
            'name' => $name,
            'has_figures' => $figures !== null,
            'figures' => $figures,
            'kpis' => $kpis,
            'collection_ratio' => $figures ? $this->collectionRatio($figures['collection'], $figures['billing']) : null,
            'parts' => $parts,
        ];
    }

    // ------------------------------------------------------------------ building

    /** @param array<int, string> $districtNames */
    protected function build(int $regionId, array $districtNames, string $month, string $segment): array
    {
        $uploads = $this->facts->liveMonths($regionId);
        $uploadId = $uploads[$month] ?? null;
        $year = (int) substr($month, 0, 4);
        $hasTargets = Vocabulary::hasTargets($segment);
        $measuredSegment = self::measuredSegment($segment);
        $ids = array_map('intval', array_keys($districtNames));

        // The previous UPLOADED month (a missing month in between is skipped, and said so on screen).
        $earlier = array_values(array_filter(array_keys($uploads), fn (string $key) => $key < $month));
        $previousMonth = $earlier[0] ?? null;
        $previousId = $previousMonth ? $uploads[$previousMonth] : null;

        // Year to date: the months of this year with a live upload, up to this one.
        $ytdIds = array_values(array_filter($uploads, fn (int $id, string $key) => str_starts_with($key, $year.'-') && $key <= $month, ARRAY_FILTER_USE_BOTH));
        $ytdMonths = count($ytdIds);

        $bySegment = $this->facts->districtFiguresBySegment(array_values(array_unique(array_filter(array_merge($ytdIds, [$uploadId, $previousId])))), $ids);
        $now = [];
        $before = [];
        $ytd = [];

        foreach ($ids as $id) {
            $now[$id] = $uploadId ? ($bySegment[$uploadId][$id] ?? []) : [];
            $before[$id] = $previousId ? ($bySegment[$previousId][$id] ?? []) : [];
            $ytd[$id] = [];

            foreach ($ytdIds as $ytdId) {
                foreach ($bySegment[$ytdId][$id] ?? [] as $group => $figures) {
                    $ytd[$id][$group] = FactReader::add($ytd[$id][$group] ?? FactReader::empty(), $figures);
                }
            }
        }

        $stored = $hasTargets ? $this->targets->forYear($ids, $year) : [];
        $rows = [];

        foreach ($districtNames as $districtId => $name) {
            $id = (int) $districtId;
            $monthly = [];
            $missing = [];

            foreach (array_keys(self::KPIS) as $kpi) {
                $monthly[$kpi] = $hasTargets ? $this->segmentTarget($stored[$id], $segment, $kpi) : null;
                $missing[$kpi] = $hasTargets && $segment === Vocabulary::ALL ? $this->missingTargets($stored[$id], $kpi) : [];
            }

            $rows[] = $this->row($id, $name, [
                'shown' => self::pick($now[$id], $segment),
                'previous' => self::pick($before[$id], $segment),
                'ytd' => self::pick($ytd[$id], $segment),
                'measured' => $hasTargets ? self::pick($now[$id], $measuredSegment) : null,
                'ytd_measured' => $hasTargets ? self::pick($ytd[$id], $measuredSegment) : null,
            ], $hasTargets ? $monthly : null, $missing, $ytdMonths);
        }

        // The total: the sum of the districts. Its target is the region's, blank unless every district with figures that
        // year (in the group measured) has one (regionTarget()).
        $sum = function (string $key) use ($rows) {
            $set = array_values(array_filter(array_column($rows, 'parts'), fn ($parts) => $parts[$key] !== null));

            return $set === [] ? null : array_reduce(array_column($set, $key), fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
        };
        $counting = array_values(array_map(fn ($row) => $row['district_id'], array_filter($rows, fn ($row) => $row['parts']['ytd_measured'] !== null)));
        $regionMonthly = null;
        $regionMissing = array_fill_keys(array_keys(self::KPIS), []);

        if ($hasTargets) {
            $regionMonthly = [];

            foreach (array_keys(self::KPIS) as $kpi) {
                $regionMonthly[$kpi] = $this->regionTarget($kpi, $segment, $stored, $counting !== [] ? $counting : $ids);
            }
        }

        $total = $this->row(0, count($districtNames) === 1 ? reset($districtNames) : 'Total', [
            'shown' => $sum('shown'),
            'previous' => $sum('previous'),
            'ytd' => $sum('ytd'),
            'measured' => $hasTargets ? $sum('measured') : null,
            'ytd_measured' => $hasTargets ? $sum('ytd_measured') : null,
        ], $regionMonthly, $regionMissing, $ytdMonths);

        foreach ($rows as &$row) {
            unset($row['parts']);
        }
        unset($row, $total['parts']);

        return [
            'region_id' => $regionId,
            'month' => $month,
            'uploaded' => $uploadId !== null,
            'segment' => $segment,
            'has_targets' => $hasTargets,
            'year' => $year,
            // False until the RCOM has typed at least one target of this view for the year ("Targets for 2026 have not been
            // set yet"); the All view counts a Private or a Government value.
            'targets_set' => $hasTargets && collect($stored)->contains(fn ($groups) => collect($segment === Vocabulary::ALL ? TargetService::SEGMENTS : [$segment])
                ->contains(fn ($group) => collect($groups[$group] ?? [])->contains(fn ($value) => $value !== null))),
            'previous_month' => $previousMonth,
            'gap_before' => $previousMonth !== null && Period::fromKey($previousMonth)->addMonth()->format('Y-m') !== $month,
            // The month's collection lacks Prev Month Payment and Offset Payment (read before they were kept).
            'collection_partial' => $uploadId !== null && $this->facts->partialUploads([$uploadId]) !== [],
            'ytd_months' => $ytdMonths,
            'districts' => $rows,
            'total' => $total,
        ];
    }

    /**
     * One district (or total) row: actuals, the monthly target, efficiency, change on last month, year to date and the share
     * of the year's target, collection ratio.
     *
     * @param  array{shown: ?array, previous: ?array, ytd: ?array, measured: ?array, ytd_measured: ?array}  $parts
     * @param  array<string, string|int|null>|null  $monthly  the monthly target of each KPI (null: this view has no targets)
     * @param  array<string, list<string>>  $missing  for the Total target: the groups whose target is missing
     */
    protected function row(int $districtId, string $name, array $parts, ?array $monthly, array $missing, int $ytdMonths): array
    {
        $figures = $parts['shown'];
        $previous = $parts['previous'];
        $kpis = [];

        foreach (array_keys(self::KPIS) as $kpi) {
            $actual = $figures[$kpi] ?? null;
            $target = $monthly[$kpi] ?? null;
            // Efficiency is measured on the group's own actual (Private + Government on the All view).
            $measured = $monthly !== null ? ($parts['measured'][$kpi] ?? null) : null;
            $ytdMeasured = $monthly !== null ? ($parts['ytd_measured'][$kpi] ?? null) : null;
            $efficiency = $this->efficiency($measured, $target);

            $kpis[$kpi] = [
                'actual' => $actual,
                'measured' => $measured,
                'target' => $target,
                'target_missing' => $missing[$kpi] ?? [],
                'year_target' => $this->yearTarget($kpi, $target),
                'efficiency' => $efficiency,
                'tone' => $this->tone($efficiency),
                'previous' => $previous[$kpi] ?? null,
                'change' => $this->change($actual, $previous[$kpi] ?? null),
                'ytd_actual' => $parts['ytd'][$kpi] ?? null,
                'ytd_measured' => $ytdMeasured,
                // Year to date is the one-year period January..month: periodTarget() with this year's uploaded months (the key
                // only pairs the value with its months).
                'ytd_target' => $this->periodTarget($kpi, [0 => $target], [0 => $ytdMonths]),
                'ytd_efficiency' => $this->efficiency($ytdMeasured, $target, $ytdMonths),
                'year_share' => $this->efficiency($ytdMeasured, $target, 12),
            ];
        }

        $measuredFigures = $parts['measured'];

        return [
            'district_id' => $districtId,
            'name' => $name,
            'has_figures' => $figures !== null,
            'figures' => $figures,
            'kpis' => $kpis,
            'collection_ratio' => $figures ? $this->collectionRatio($figures['collection'], $figures['billing']) : null,
            // The Total (Private + Government) collection ratio, for the Districts page's Total column.
            'measured_collection_ratio' => $measuredFigures ? $this->collectionRatio($measuredFigures['collection'], $measuredFigures['billing']) : null,
            'previous_collection_ratio' => $previous ? $this->collectionRatio($previous['collection'], $previous['billing']) : null,
            'unbilled_share' => $figures ? $this->share($figures['unbilled'], $figures['accounts']) : null,
            'estimated_share' => $figures ? $this->share($figures['estimated'], $figures['accounts']) : null,
            'parts' => $parts,
        ];
    }

    /**
     * The figures of one view from figures split by group: a group's own; `all` and `total` = Private + Government (the counted
     * groups, CategoryGroups::countedSegments()). A Not counted group is never added in. Null when the district has none.
     *
     * @param  array<string, array>  $bySegment
     */
    public static function pick(array $bySegment, string $which): ?array
    {
        $parts = match ($which) {
            Vocabulary::ALL, 'total' => CategoryGroups::countedSegments(),
            default => CategoryGroups::isCounted($which) ? [$which] : [],
        };
        $found = array_values(array_filter(array_map(fn ($group) => $bySegment[$group] ?? null, $parts)));

        return $found === [] ? null : array_reduce($found, fn ($carry, $figures) => FactReader::add($carry, $figures), FactReader::empty());
    }

    /** What a view's target is measured against: the group itself, Private + Government (`total`) on the All view. */
    public static function measuredSegment(string $segment): string
    {
        return $segment === Vocabulary::ALL ? 'total' : $segment;
    }

    /**
     * The routes on top of the district page: the lowest collection ratios, routes with customers and no billing, and routes
     * whose collection is far above their billing ("check late payments").
     *
     * @return list<array{route_code: string, reason: string, kind: string}>
     */
    protected function routesNeedingAttention(array $routes): array
    {
        $items = [];

        foreach ($routes as $route) {
            if ($route['figures']['accounts'] > 0 && $route['figures']['billing'] === 0) {
                $items[] = ['route_code' => $route['route_code'], 'kind' => 'zero_billing', 'reason' => 'No billing this month for '.number_format($route['figures']['accounts']).' customers.'];
            } elseif ($route['collection_ratio'] !== null && $route['collection_ratio'] > self::COLLECTION_FAR_ABOVE) {
                $items[] = ['route_code' => $route['route_code'], 'kind' => 'far_above', 'reason' => $this->collectionRatioSentence($route['collection_ratio']).': check late payments.'];
            }
        }

        $lowest = collect($routes)
            ->filter(fn ($route) => $route['collection_ratio'] !== null && $route['collection_ratio'] < 1)
            ->sortBy('collection_ratio')
            ->take(5);

        foreach ($lowest as $route) {
            $items[] = ['route_code' => $route['route_code'], 'kind' => 'low_collection', 'reason' => 'Low collection: '.$this->collectionRatioSentence($route['collection_ratio']).'.'];
        }

        return $items;
    }

    // ------------------------------------------------------------------ caching

    /** Cached by the viewer's reach + region + arguments + the region's books version (bumped on publish, void, targets). */
    protected function cached(string $name, User $user, int $regionId, array $args, callable $build): array
    {
        $key = 'commercial:kpi:'.$name.':'.md5($this->scope->keyFor($user).'|'.$regionId.'|'.implode('|', $args).'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), $build);
    }

    protected function cachedRegion(string $name, int $regionId, array $args, callable $build): array
    {
        $key = 'commercial:kpi:'.$name.':'.md5($regionId.'|'.implode('|', $args).'|'.CommercialBooksVersion::fingerprint([$regionId]));

        return Cache::remember($key, max(1, (int) config('gwl.commercial_cache_seconds', 600)), $build);
    }

    // ------------------------------------------------------------------ targets

    /**
     * The monthly target of a view for one KPI from a district's stored values ([segment][kpi], TargetService::forYear()):
     * Private or Government their own value, All the Total (Private + Government, both needed). It is the same
     * for every month of the year.
     *
     * @param  array<string, array<string, string|int|null>>  $stored
     */
    public function segmentTarget(array $stored, string $segment, string $kpi): string|int|null
    {
        return match ($segment) {
            Vocabulary::PRIVATE, Vocabulary::MDA => $this->monthTarget($kpi, $stored[$segment][$kpi] ?? null),
            Vocabulary::ALL => $this->totalTarget($kpi, $stored[Vocabulary::PRIVATE][$kpi] ?? null, $stored[Vocabulary::MDA][$kpi] ?? null),
            default => null,
        };
    }

    /** The target of any month of the year: the stored monthly value itself (sales "1234.500", money pesewas); null if blank. */
    public function monthTarget(string $kpi, string|int|null $monthly): string|int|null
    {
        if ($monthly === null) {
            return null;
        }

        return $kpi === 'sales' ? Volume::normalise($monthly) : (int) $monthly;
    }

    /** Total (Private + Government) monthly target: the sum when BOTH exist, else null (never a partial sum). */
    public function totalTarget(string $kpi, string|int|null $private, string|int|null $government): string|int|null
    {
        if ($private === null || $government === null) {
            return null;
        }

        return $kpi === 'sales' ? Volume::add($private, $government) : (int) $private + (int) $government;
    }

    /**
     * The groups whose target is missing for a Total (Private + Government) target of one KPI; [] when both exist.
     *
     * @param  array<string, array<string, string|int|null>>  $stored
     * @return list<string> segment keys
     */
    public function missingTargets(array $stored, string $kpi): array
    {
        return array_values(array_filter(TargetService::SEGMENTS, fn ($segment) => ($stored[$segment][$kpi] ?? null) === null));
    }

    /** The year's target: the monthly value x 12; null without one. */
    public function yearTarget(string $kpi, string|int|null $monthly): string|int|null
    {
        return $this->targetFor($kpi, $monthly, 12);
    }

    /** The monthly value x a number of months (year to date: the months with a live upload); null without a target or months. */
    public function targetFor(string $kpi, string|int|null $monthly, int $months): string|int|null
    {
        if ($monthly === null || $months < 1) {
            return null;
        }

        return $kpi === 'sales' ? bcmul(Volume::normalise($monthly), (string) $months, 3) : (int) $monthly * $months;
    }

    /**
     * The target of a period of uploaded months: for each year, that year's monthly value x the number of the period's months
     * in that year (targetFor()), added up. Null when the period has no months, or when any year with months has no target
     * (never a partial sum). Year to date is the special case of one year: January..month.
     *
     * @param  array<int, string|int|null>  $monthlyByYear  [year => monthly value]
     * @param  array<int, int>  $monthsByYear  [year => uploaded months of the period in that year]
     */
    public function periodTarget(string $kpi, array $monthlyByYear, array $monthsByYear): string|int|null
    {
        $monthsByYear = array_filter($monthsByYear, fn ($months) => $months > 0);

        if ($monthsByYear === []) {
            return null;
        }

        $total = $kpi === 'sales' ? '0.000' : 0;

        foreach ($monthsByYear as $year => $months) {
            $part = $this->targetFor($kpi, $monthlyByYear[$year] ?? null, $months);

            if ($part === null) {
                return null;
            }

            $total = $kpi === 'sales' ? Volume::add($total, $part) : $total + (int) $part;
        }

        return $total;
    }

    /** The change between two efficiencies in percentage points (one decimal); null when either is missing. */
    public function points(?float $now, ?float $before): ?float
    {
        if ($now === null || $before === null) {
            return null;
        }

        return (float) Decimal::round(bcsub(number_format($now, 1, '.', ''), number_format($before, 1, '.', ''), 1), 1);
    }

    /**
     * Efficiency in percent (one decimal): actual / (monthly target x months) x 100. One month for a month, the months with an
     * upload for year to date, 12 for the share of the year's target. Null without an actual, a target or on a zero target.
     */
    public function efficiency(string|int|null $actual, string|int|null $monthly, int $months = 1): ?float
    {
        if ($actual === null || $monthly === null || $months < 1 || bccomp((string) $monthly, '0', 6) === 0) {
            return null;
        }

        $ratio = bcdiv(bcmul((string) $actual, '100', 6), bcmul((string) $monthly, (string) $months, 6), 6);

        return (float) Decimal::round($ratio, 1);
    }

    /**
     * The region's monthly target of one KPI for a view: the sum of its districts' targets (segmentTarget()), null unless
     * every district that counts has one. `$counting` = the districts with figures that year (when none has figures yet:
     * every district of the region).
     *
     * @param  array<int, array<string, array<string, string|int|null>>>  $stored  by district id (TargetService::forYear())
     * @param  iterable<int>  $counting
     */
    public function regionTarget(string $kpi, string $segment, array $stored, iterable $counting): string|int|null
    {
        $ids = collect($counting)->map(fn ($id) => (int) $id)->unique();

        if ($ids->isEmpty()) {
            return null;
        }

        $total = $kpi === 'sales' ? '0.000' : 0;

        foreach ($ids as $id) {
            $value = $this->segmentTarget($stored[$id] ?? TargetService::blank(), $segment, $kpi);

            if ($value === null) {
                return null;
            }

            $total = $kpi === 'sales' ? Volume::add($total, $value) : $total + (int) $value;
        }

        return $total;
    }

    // ------------------------------------------------------------------ collection (Total Payments)

    /**
     * Collection = Total Payments = Paid This Month + Prev Month Payment + Offset Payment, as in the company's "Revenue Summary
     * Report By Category" (its Collection Ratio is Total Payments / Billing For Period). Defined ONCE, here, in its two forms:
     * this one in PHP (the facts are built with it) and totalPaymentsSql() for queries on customer rows. A part the file did
     * not have (NULL on rows stored before the parts were kept) counts as nothing, and the month is marked partial.
     */
    public static function totalPayments(int $paidThisMonth, ?int $prevMonthPayment, ?int $offsetPayment): int
    {
        return $paidThisMonth + (int) $prevMonthPayment + (int) $offsetPayment;
    }

    /** The SQL twin of totalPayments() for a customer-row table or alias (e.g. "com_customer_months", "sofar"). */
    public static function totalPaymentsSql(string $table = 'com_customer_months'): string
    {
        return '('.$table.'.paid_this_month + COALESCE('.$table.'.prev_month_payment, 0) + COALESCE('.$table.'.offset_payment, 0))';
    }

    /**
     * The SQL twin of Total Arrears on customer rows (BillingUploadService writes the same rule into the facts' `owed_balance`):
     * balances above zero only, a credit never netted. The closing balance is the plain SUM(balance_due).
     */
    public static function totalArrearsSql(string $table = 'com_customer_months'): string
    {
        return 'CASE WHEN '.$table.'.balance_due > 0 THEN '.$table.'.balance_due ELSE 0 END';
    }

    /** The SQL twin of the credits (the facts' `credit_balance`): a negative balance kept as a positive amount. */
    public static function creditSql(string $table = 'com_customer_months'): string
    {
        return 'CASE WHEN '.$table.'.balance_due < 0 THEN 0 - '.$table.'.balance_due ELSE 0 END';
    }

    // ------------------------------------------------------------------ ratios

    /** collection / billing as a fraction (1.03 = GH¢ 103 collected for every GH¢ 100 billed); null when nothing was billed. */
    public function collectionRatio(?int $collection, ?int $billing): ?float
    {
        $ratio = Decimal::ratio($collection, $billing, 6);

        return $ratio === null ? null : (float) $ratio;
    }

    /** "GH¢ 103 collected for every GH¢ 100 billed", or a plain sentence when nothing was billed. */
    public function collectionRatioSentence(?float $ratio): string
    {
        return $ratio === null
            ? 'Nothing was billed, so there is no collection ratio.'
            : 'GH¢ '.number_format($ratio * 100, 0).' collected for every GH¢ 100 billed';
    }

    /** part / whole x 100 (one decimal), null on a zero whole. */
    public function share(string|int|null $part, string|int|null $whole): ?float
    {
        $ratio = Decimal::ratio($part ?? 0, $whole, 6);

        return $ratio === null ? null : (float) Decimal::round(bcmul($ratio, '100', 6), 1);
    }

    /** Change from one value to the next in percent (one decimal); null when there is nothing to compare with. */
    public function change(string|int|null $now, string|int|null $before): ?float
    {
        if ($now === null || $before === null || bccomp((string) $before, '0', 6) === 0) {
            return null;
        }

        $ratio = bcdiv(bcsub((string) $now, (string) $before, 6), ltrim((string) $before, '-'), 6);

        return (float) Decimal::round(bcmul($ratio, '100', 6), 1);
    }

    /**
     * The colour bands of a collection ratio (collection / billing) on the Dashboard's heat table and its PDF, defined ONCE:
     * from the highest band down, a ratio at or above `min` percent is in that band. `pdf` is the literal fill of the PDF
     * (Dompdf has no CSS variables); the screen colours the same keys with `com-heat-{key}` (tokens, light and dark).
     */
    public const RATIO_BANDS = [
        'high' => ['min' => 90, 'label' => '90% and over', 'pdf' => '#9ec5ee'],
        'good' => ['min' => 85, 'label' => '85% to under 90%', 'pdf' => '#c7ddf5'],
        'fair' => ['min' => 80, 'label' => '80% to under 85%', 'pdf' => '#e6effa'],
        'low' => ['min' => null, 'label' => 'Under 80%', 'pdf' => '#fbdcb8'],
    ];

    /** The RATIO_BANDS key of a collection ratio (a fraction, 0.86 = 86%); null without a ratio. */
    public function ratioBand(?float $ratio): ?string
    {
        if ($ratio === null) {
            return null;
        }

        $percent = bcmul(number_format($ratio, 6, '.', ''), '100', 4);

        foreach (self::RATIO_BANDS as $key => $band) {
            if ($band['min'] === null || bccomp($percent, (string) $band['min'], 4) >= 0) {
                return $key;
            }
        }

        return null;
    }

    /** green at 100 % and above, amber from 85 %, red below; null without an efficiency. */
    public function tone(?float $efficiency): ?string
    {
        return match (true) {
            $efficiency === null => null,
            $efficiency >= 100 => 'success',
            $efficiency >= 85 => 'warning',
            default => 'danger',
        };
    }
}
