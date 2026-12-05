<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\Region;
use App\Models\User;
use App\Services\Distribution\DistributionBooksVersion;
use App\Services\Distribution\DistributionScope;
use App\Services\Distribution\SupplyReader;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;

/**
 * Non-revenue water (NRW), INDICATIVE: the ONLY place it is worked out (docs/23-module-commercial.md section 13). The
 * Commercial NRW screen, its chart, ranking, the Overview's "Things to look at", the exports and the Distribution NRW view all
 * call it; there is no SQL twin and nothing is computed in Blade or Livewire.
 *
 * For a district and a month:
 *  - supplied = the SIV Volume supplied that Distribution STORED (read only through Distribution's SupplyReader; never
 *    Final - Initial again);
 *  - billed = the Commercial billed volume (Sales, the `Consume` m3) of ALL customers (All = Private + Government (MDAs); never Private
 *    only), from the facts of the live upload (FactReader; never the customer rows);
 *  - joined by district_id, never by a name;
 *  - nrw_m3 = supplied - billed (bcmath; a negative one is kept and flagged "check meters or timing", never clipped),
 *    nrw_pct = nrw_m3 / supplied x 100 and billed_per_100_supplied = billed / supplied x 100 (null unless supplied > 0),
 *    estimated_share = bills billed on an estimate (either estimate) / customers (CommercialKpiService::share(), the billing analytics' definition),
 *    billed_rate = billing for the period / billed m3 (pesewas per m3) and value_lost = nrw_m3 x that rate (pesewas), only when
 *    nrw_m3 > 0 and billed > 0.
 *
 * Exactly one status per district-month, the first that applies (STATUS_ORDER): no_supply, no_billing, supply_not_positive,
 * reading_gap (Initial differs from the previous reading's Final by more than GAP_TOLERANCE; none for a first month), ok.
 * Only `ok` rows are ranked and counted in a region total; the others are still shown with their figures and the warning.
 * There is NO NRW target. Money (billed_rate, value_lost) needs commercial.view; the Distribution view gets volumes only (the
 * money keys and the estimated share are removed, not blanked).
 */
class NrwService
{
    public const OK = 'ok';

    public const NO_SUPPLY = 'no_supply';

    public const NO_BILLING = 'no_billing';

    public const SUPPLY_NOT_POSITIVE = 'supply_not_positive';

    public const READING_GAP = 'reading_gap';

    /** The order the statuses win in. */
    public const STATUS_ORDER = [self::NO_SUPPLY, self::NO_BILLING, self::SUPPLY_NOT_POSITIVE, self::READING_GAP, self::OK];

    public const STATUS_LABELS = [
        self::OK => 'OK',
        self::NO_SUPPLY => 'No supply entered',
        self::NO_BILLING => 'No billing',
        self::SUPPLY_NOT_POSITIVE => 'Supply zero or negative',
        self::READING_GAP => 'Reading gap',
    ];

    public const STATUS_REASONS = [
        self::OK => 'Both sides are in.',
        self::NO_SUPPLY => 'No supply input volume is entered in Distribution for this month.',
        self::NO_BILLING => 'No live billing upload covers this district and month.',
        self::SUPPLY_NOT_POSITIVE => 'The volume supplied is zero or negative (a meter reset or a typing mistake?).',
        self::READING_GAP => 'The initial reading differs from the previous final reading: supply between the two readings is missed or counted twice.',
    ];

    /** Initial vs the previous Final, in m3: within this is no gap. The ONE tolerance. */
    public const GAP_TOLERANCE = '0.010';

    public const TREND_MONTHS = 12;

    public const ROLLING_MONTHS = 3;

    public const REACH_COMMERCIAL = 'commercial';

    public const REACH_DISTRIBUTION = 'distribution';

    /** What a peer row of the ranking carries: nothing else about a peer. */
    public const RANK_COLUMNS = ['name', 'nrw_pct', 'rank', 'is_you'];

    /** Removed for a viewer without commercial.view. */
    public const MONEY_KEYS = ['billed_rate', 'value_lost'];

    /** Removed on the Distribution view (volumes only). */
    public const COMMERCIAL_ONLY_KEYS = ['billed_rate', 'value_lost', 'estimated_share'];

    public const INDICATIVE = 'Indicative: the bill month and the meter month are not the same instant.';

    public const NEGATIVE_NOTE = 'Billed more than supplied: check meters or timing.';

    public function __construct(
        protected CommercialScope $scope,
        protected DistributionScope $distribution,
        protected SupplyReader $supply,
        protected FactReader $facts,
        protected CommercialKpiService $kpi,
    ) {}

    /** NRW needs both modules: with either switched off there is no NRW anywhere. */
    public static function enabled(): bool
    {
        return (bool) config('gwl.commercial_module_enabled') && (bool) config('gwl.distribution_module_enabled');
    }

    // ------------------------------------------------------------------ the calculation (the only one)

    /**
     * One district-month (or a region total, from summed inputs).
     *
     * @param  array{volume_supplied: string|null, initial?: string|null, final?: string|null, previous_final?: string|null, status: string}|null  $supply  a SupplyReader row
     * @param  array{sales: string, billing: int, estimated: int, accounts: int}|null  $billing  All-segment facts, null without a live upload covering it
     */
    public function evaluate(?array $supply, ?array $billing): array
    {
        $supplied = $supply && $supply['status'] === SupplyReader::ENTERED && $supply['volume_supplied'] !== null ? Volume::normalise($supply['volume_supplied']) : null;
        $billed = $billing ? Volume::normalise($billing['sales']) : null;
        $positive = $supplied !== null && bccomp($supplied, '0', 3) > 0;
        $nrw = $supplied !== null && $billed !== null ? bcsub($supplied, $billed, 3) : null;

        $status = match (true) {
            $supplied === null => self::NO_SUPPLY,
            $billed === null => self::NO_BILLING,
            ! $positive => self::SUPPLY_NOT_POSITIVE,
            $this->hasGap($supply) => self::READING_GAP,
            default => self::OK,
        };

        $hasValue = $nrw !== null && bccomp($nrw, '0', 3) > 0 && $billed !== null && bccomp($billed, '0', 3) > 0;

        return [
            'status' => $status,
            'supplied_m3' => $supplied,
            'billed_m3' => $billed,
            'nrw_m3' => $nrw,
            'nrw_pct' => $positive && $nrw !== null ? $this->percent($nrw, $supplied) : null,
            'billed_per_100_supplied' => $positive && $billed !== null ? $this->percent($billed, $supplied) : null,
            'negative' => $nrw !== null && bccomp($nrw, '0', 3) < 0,
            'estimated_share' => $billing ? $this->kpi->share($billing['estimated'], $billing['accounts']) : null,
            'billed_rate' => $billing && $billed !== null && bccomp($billed, '0', 3) > 0 ? (int) Decimal::round(bcdiv((string) $billing['billing'], $billed, 6), 0) : null,
            'value_lost' => $hasValue ? (int) Decimal::round(bcdiv(bcmul($nrw, (string) $billing['billing'], 6), $billed, 6), 0) : null,
            'initial' => $supply['initial'] ?? null,
            'final' => $supply['final'] ?? null,
        ];
    }

    /** Whether the Initial reading differs from the previous reading's Final (none for a first month). */
    public function hasGap(?array $supply): bool
    {
        if (($supply['previous_final'] ?? null) === null || ($supply['initial'] ?? null) === null) {
            return false;
        }

        return ! Decimal::within(Volume::normalise($supply['initial']), Volume::normalise($supply['previous_final']), self::GAP_TOLERANCE);
    }

    /** a / b x 100, one decimal (half away from zero), bcmath until the end. */
    protected function percent(string $part, string $whole): ?float
    {
        $ratio = Decimal::ratio($part, $whole, 8);

        return $ratio === null ? null : (float) Decimal::round(bcmul($ratio, '100', 8), 1);
    }

    // ------------------------------------------------------------------ the screens

    /**
     * Everything an NRW screen or export shows for one region and month, inside the viewer's reach of the module whose screen
     * it is: the district table, the region total (ok districts only), the status counts and the 12-month trend.
     *
     * @param  string  $reach  REACH_COMMERCIAL (CommercialScope) or REACH_DISTRIBUTION (DistributionScope)
     */
    public function report(User $user, string $reach, int|string|null $pickedRegion = null, ?string $month = null): array
    {
        $reach = $reach === self::REACH_DISTRIBUTION ? self::REACH_DISTRIBUTION : self::REACH_COMMERCIAL;
        [$regionId, $districts] = $this->reachOf($user, $reach, $pickedRegion);
        $money = $reach === self::REACH_COMMERCIAL && $this->scope->can($user, 'commercial.view');
        $empty = ['reach' => $reach, 'region_id' => $regionId, 'region_name' => null, 'months' => [], 'month' => null, 'money' => $money, 'estimated' => $reach === self::REACH_COMMERCIAL, 'rows' => [], 'total' => null, 'status_counts' => [], 'trend' => null];

        if (! $regionId || $districts->isEmpty()) {
            return $empty;
        }

        $ids = $districts->pluck('id')->map(fn ($id) => (int) $id)->all();
        $billingMonths = array_keys($this->facts->liveMonths($regionId));
        $supplyMonths = $this->supply->months($ids);
        $months = array_values(array_unique(array_merge($billingMonths, $supplyMonths)));
        rsort($months);

        if ($months === []) {
            return ['region_name' => Region::query()->whereKey($regionId)->value('region_name')] + $empty;
        }

        $both = array_values(array_intersect($months, $billingMonths, $supplyMonths));
        $month = in_array($month, $months, true) ? $month : ($both[0] ?? $months[0]);
        $key = 'commercial:nrw:report:'.md5(implode('|', [
            $reach, $reach === self::REACH_DISTRIBUTION ? $this->distribution->keyFor($user) : $this->scope->keyFor($user),
            $regionId, $month, $money ? 'm' : 'v', implode(',', $ids), implode(',', $months),
            CommercialBooksVersion::fingerprint([$regionId]), DistributionBooksVersion::fingerprint([$regionId]),
        ]));

        return Cache::remember($key, $this->cacheSeconds(), function () use ($reach, $regionId, $districts, $ids, $months, $month, $money) {
            $trendMonths = $this->trendMonths($month);
            $grid = $this->grid($regionId, $ids, $trendMonths);
            $names = $districts->pluck('district_name', 'id');

            $rows = [];
            $counts = array_fill_keys(self::STATUS_ORDER, 0);

            foreach ($names as $id => $name) {
                $cell = $grid[(int) $id][$month];
                $counts[$cell['status']]++;
                $rows[] = ['district_id' => (int) $id, 'name' => $name] + $this->strip($cell, $reach, $money);
            }

            usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

            $regionTrend = [];
            $districtTrend = [];

            foreach ($trendMonths as $m) {
                $regionTrend[] = $this->regionPoint($grid, $ids, $m);

                foreach ($ids as $id) {
                    $districtTrend[$id][] = $this->point($grid[$id][$m], $m);
                }
            }

            return [
                'reach' => $reach,
                'region_id' => $regionId,
                'region_name' => Region::query()->whereKey($regionId)->value('region_name'),
                'months' => $months,
                'month' => $month,
                'money' => $money,
                'estimated' => $reach === self::REACH_COMMERCIAL,
                'rows' => $rows,
                'total' => $this->strip($this->regionTotal($grid, $ids, $month), $reach, $money),
                'status_counts' => $counts,
                'trend' => [
                    'months' => $trendMonths,
                    'region' => $this->withRolling($regionTrend),
                    'districts' => array_map(fn (array $points) => $this->withRolling($points), $districtTrend),
                ],
            ];
        });
    }

    /**
     * The NRW ranking of the viewer's region (Commercial): the ONE use of CommercialScope::peerDistricts() for NRW. Only `ok`
     * districts are ranked, on NRW % with the lowest first (ties share a rank); each row carries ONLY RANK_COLUMNS. A district
     * user learns nothing else about a peer: not supplied, billed, a status or a reason.
     *
     * @return array{month: string, region_name: string|null, rows: list<array{name: string, nrw_pct: float, rank: int, is_you: bool}>, sentence: string|null}
     */
    public function rankingPeers(User $user, string $month, int|string|null $pickedRegion = null): array
    {
        $peers = $this->scope->peerDistricts($user, $pickedRegion, 'commercial.view_nrw')->orderBy('district_name')->get(['districts.id', 'districts.district_name', 'districts.region_id']);
        $empty = ['month' => $month, 'region_name' => null, 'rows' => [], 'sentence' => null];

        if ($peers->isEmpty() || ! Period::fromKey($month)) {
            return $empty;
        }

        $regionId = (int) $peers->first()->region_id;
        $ids = $peers->pluck('id')->map(fn ($id) => (int) $id)->all();
        $grid = $this->grid($regionId, $ids, [$month]);
        $own = $this->scope->ownDistrictId($user);

        $rows = [];

        foreach ($peers as $peer) {
            $cell = $grid[(int) $peer->id][$month];

            if ($cell['status'] === self::OK) {
                $rows[] = ['name' => $peer->district_name, 'nrw_pct' => $cell['nrw_pct'], 'rank' => null, 'is_you' => $own !== null && (int) $peer->id === $own];
            }
        }

        usort($rows, fn ($a, $b) => [$a['nrw_pct'], $a['name']] <=> [$b['nrw_pct'], $b['name']]);
        $previous = null;
        $rank = 0;

        foreach ($rows as $i => &$row) {
            if ($row['nrw_pct'] !== $previous) {
                $rank = $i + 1;
                $previous = $row['nrw_pct'];
            }

            $row['rank'] = $rank;
        }
        unset($row);

        $mine = collect($rows)->firstWhere('is_you', true);
        $ownIsPeer = $own !== null && in_array($own, $ids, true);

        return [
            'month' => $month,
            'region_name' => Region::query()->whereKey($regionId)->value('region_name'),
            'rows' => array_map(fn ($row) => array_intersect_key($row, array_flip(self::RANK_COLUMNS)), $rows),
            'sentence' => $mine
                ? 'You are '.app(RankingService::class)->ordinal($mine['rank']).' of '.count($rows).' on NRW (lowest is best).'
                : ($ownIsPeer ? 'Your district is not ranked this month: '.lcfirst(self::STATUS_REASONS[$grid[$own][$month]['status']]) : null),
        ];
    }

    /**
     * "Things to look at" lines for the Commercial Overview (factual, one month), handed to InsightService. Empty unless NRW
     * is switched on and the viewer holds commercial.view_nrw.
     *
     * @return list<array{tone: string, text: string, route: string, params: array}>
     */
    public function insights(User $user, string $month, int|string|null $pickedRegion = null): array
    {
        if (! self::enabled() || ! $this->scope->can($user, 'commercial.view_nrw')) {
            return [];
        }

        $report = $this->report($user, self::REACH_COMMERCIAL, $pickedRegion, $month);

        if ($report['month'] !== $month || $report['rows'] === []) {
            return [];
        }

        // A region where Distribution has not recorded any supply in the last twelve months is not told about it every month.
        $recording = collect($report['trend']['districts'])->flatten(1)->contains(fn ($point) => $point['status'] !== self::NO_SUPPLY);

        if (! $recording) {
            return [];
        }

        $label = Period::label(Period::fromKey($month));
        $params = ['month' => $month];
        $items = [];
        $ok = collect($report['rows'])->where('status', self::OK)->sortByDesc('nrw_pct');

        if ($highest = $ok->first()) {
            $items[] = ['tone' => 'info', 'text' => 'NRW in '.$highest['name'].' is '.Format::percent($highest['nrw_pct']).' this month'.($ok->count() > 1 ? ', the highest of the region' : '').' (indicative).', 'route' => 'commercial.nrw', 'params' => $params];
        }

        $byStatus = collect($report['rows'])->groupBy('status');
        $sentences = [
            self::NO_SUPPLY => fn (string $names) => $names.' '.(str_contains($names, ',') ? 'have' : 'has').' no supply entered for '.$label.'.',
            self::READING_GAP => fn (string $names) => $names.': the initial reading of '.$label.' does not match the previous final reading.',
            self::SUPPLY_NOT_POSITIVE => fn (string $names) => $names.': the volume supplied in '.$label.' is zero or negative.',
        ];

        foreach ($sentences as $status => $sentence) {
            if ($rows = $byStatus->get($status)) {
                $items[] = ['tone' => $status === self::NO_SUPPLY ? 'info' : 'warning', 'text' => $sentence($rows->pluck('name')->join(', ', ' and ')), 'route' => 'commercial.nrw', 'params' => $params];
            }
        }

        if ($negative = $ok->where('negative', true)->pluck('name')->join(', ', ' and ')) {
            $items[] = ['tone' => 'warning', 'text' => $negative.': billed more than supplied in '.$label.', check meters or timing.', 'route' => 'commercial.nrw', 'params' => $params];
        }

        return $items;
    }

    // ------------------------------------------------------------------ building blocks

    /**
     * The region and the districts on screen, decided ONLY by the scope of the module whose screen it is.
     *
     * @return array{0: int|null, 1: EloquentCollection<int, District>}
     */
    protected function reachOf(User $user, string $reach, int|string|null $pickedRegion): array
    {
        if ($reach === self::REACH_COMMERCIAL) {
            $regionId = $this->scope->regionFor($user, $pickedRegion);

            return [$regionId, $regionId
                ? $this->scope->districtsIn($user, $regionId)->where('districts.region_id', $regionId)->orderBy('district_name')->get(['districts.id', 'districts.district_name', 'districts.region_id'])
                : new EloquentCollection];
        }

        $scope = $this->distribution;
        $regionId = null;

        if ($scope->readsManyRegions($user)) {
            $regions = $scope->regions($user);
            $regionId = $pickedRegion && (clone $regions)->whereKey((int) $pickedRegion)->exists()
                ? (int) $pickedRegion
                : $regions->orderBy('region_name')->value('regions.id');
        }

        $districts = $scope->districtsIn($user, $regionId)->orderBy('district_name')->get(['districts.id', 'districts.district_name', 'districts.region_id']);
        $regionId ??= $districts->first()?->region_id;

        return [$regionId ? (int) $regionId : null, $districts->where('region_id', $regionId)->values()];
    }

    /**
     * Every cell of these districts and months, keyed [district id][month]: supply through SupplyReader (Distribution's
     * rules), billing from the facts of the region's live uploads (All segment). Cached per region, months and both books.
     *
     * @param  list<int>  $districtIds
     * @param  list<string>  $months
     * @return array<int, array<string, array>>
     */
    protected function grid(int $regionId, array $districtIds, array $months): array
    {
        sort($districtIds);
        $key = 'commercial:nrw:grid:'.md5(implode('|', [$regionId, implode(',', $districtIds), implode(',', $months), CommercialBooksVersion::fingerprint([$regionId]), DistributionBooksVersion::fingerprint([$regionId])]));

        return Cache::remember($key, $this->cacheSeconds(), function () use ($regionId, $districtIds, $months) {
            $supply = $this->supply->forDistricts($districtIds, $months);
            $uploads = array_intersect_key($this->facts->liveMonths($regionId), array_flip($months));
            $figures = $uploads === [] ? [] : $this->facts->districtFiguresBySegment(array_values($uploads), $districtIds);
            $grid = [];

            foreach ($districtIds as $id) {
                foreach ($months as $month) {
                    $uploadId = $uploads[$month] ?? null;
                    $all = $uploadId ? CommercialKpiService::pick($figures[$uploadId][$id] ?? [], Vocabulary::ALL) : null;
                    $billing = $all ? ['sales' => $all['sales'], 'billing' => $all['billing'], 'estimated' => $all['estimated'], 'accounts' => $all['accounts']] : null;
                    $grid[$id][$month] = $this->evaluate($supply[$id][$month] ?? null, $billing) + ['_billing' => $billing];
                }
            }

            return $grid;
        });
    }

    /** The region total of a month: the `ok` districts only, through the same evaluate(). */
    protected function regionTotal(array $grid, array $ids, string $month): array
    {
        $supplied = '0.000';
        $billing = ['sales' => '0.000', 'billing' => 0, 'estimated' => 0, 'accounts' => 0];
        $ok = 0;

        foreach ($ids as $id) {
            $cell = $grid[$id][$month];

            if ($cell['status'] !== self::OK) {
                continue;
            }

            $ok++;
            $supplied = bcadd($supplied, $cell['supplied_m3'], 3);
            $billing['sales'] = bcadd($billing['sales'], $cell['_billing']['sales'], 3);

            foreach (['billing', 'estimated', 'accounts'] as $field) {
                $billing[$field] += $cell['_billing'][$field];
            }
        }

        $total = $ok > 0
            ? $this->evaluate(['status' => SupplyReader::ENTERED, 'volume_supplied' => $supplied], $billing)
            : $this->evaluate(null, null);

        unset($total['initial'], $total['final']);

        return ['ok_count' => $ok, 'count' => count($ids)] + $total;
    }

    /** A point of a district's trend: a non-ok month is a gap (null figures) with its reason. */
    protected function point(array $cell, string $month): array
    {
        $ok = $cell['status'] === self::OK;

        return [
            'month' => $month,
            'status' => $cell['status'],
            'reason' => $ok ? null : self::STATUS_LABELS[$cell['status']].': '.self::STATUS_REASONS[$cell['status']],
            'nrw_pct' => $ok ? $cell['nrw_pct'] : null,
            'nrw_m3' => $ok ? $cell['nrw_m3'] : null,
            'supplied_m3' => $ok ? $cell['supplied_m3'] : null,
        ];
    }

    /** A point of the region's trend: the month's ok districts, or a gap when none is ok. */
    protected function regionPoint(array $grid, array $ids, string $month): array
    {
        $total = $this->regionTotal($grid, $ids, $month);
        $ok = $total['ok_count'] > 0;

        return [
            'month' => $month,
            'status' => $ok ? self::OK : 'none',
            'reason' => $ok ? null : 'No district has both the supply and the billing in.',
            'ok_count' => $total['ok_count'],
            'nrw_pct' => $ok ? $total['nrw_pct'] : null,
            'nrw_m3' => $ok ? $total['nrw_m3'] : null,
            'supplied_m3' => $ok ? $total['supplied_m3'] : null,
        ];
    }

    /** The 3-month rolling NRW %: (sum of NRW m3) / (sum of supplied m3) of the window, only when all three months are in. */
    protected function withRolling(array $points): array
    {
        foreach ($points as $i => $point) {
            $window = array_slice($points, max(0, $i - self::ROLLING_MONTHS + 1), self::ROLLING_MONTHS);
            $complete = count($window) === self::ROLLING_MONTHS && collect($window)->every(fn ($p) => $p['nrw_m3'] !== null);
            $points[$i]['rolling_pct'] = $complete
                ? $this->percent(Volume::sum(array_column($window, 'nrw_m3')), Volume::sum(array_column($window, 'supplied_m3')))
                : null;
        }

        return $points;
    }

    /** The months of the trend: the twelve ending at the month on screen, oldest first. */
    protected function trendMonths(string $month): array
    {
        $end = Period::fromKey($month);
        $months = [];

        for ($i = self::TREND_MONTHS - 1; $i >= 0; $i--) {
            $months[] = $end->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        return $months;
    }

    /** Removes what this viewer may not have (keys gone, not blanked) and the internal inputs. */
    protected function strip(array $cell, string $reach, bool $money): array
    {
        $drop = ['_billing'];

        if ($reach === self::REACH_DISTRIBUTION) {
            $drop = array_merge($drop, self::COMMERCIAL_ONLY_KEYS);
        } elseif (! $money) {
            $drop = array_merge($drop, self::MONEY_KEYS);
        }

        return array_diff_key($cell, array_flip($drop));
    }

    protected function cacheSeconds(): int
    {
        return max(1, (int) config('gwl.commercial_cache_seconds', 600));
    }
}
