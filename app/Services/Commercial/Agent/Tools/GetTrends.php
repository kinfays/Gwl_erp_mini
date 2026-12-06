<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\TrendService;

/**
 * How the figures moved (TrendService::trends(), up to 24 uploaded months) for the person's reach or one district in it,
 * plus how the ranks of the region's districts moved since the previous uploaded month (two RankingService::rankingPeers()
 * calls: name and rank only).
 */
class GetTrends extends CommercialTool
{
    /** Uploaded months of the series sent to the model (the newest ones). */
    public const SERIES_MONTHS = 12;

    public function __construct(
        CommercialScope $scope,
        CommercialKpiService $kpi,
        protected TrendService $trends,
        protected RankingService $rankings,
    ) {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_trends';
    }

    public function description(): string
    {
        return 'How sales, billing and collection moved: this month against the previous uploaded month, the same month last year and the 3-month average (with up / down / steady), year to date, efficiency and its move in points, a month-by-month series (up to 12 uploaded months, also collection ratio, Total Arrears, not-billed and estimated shares), and how the districts\' ranks moved since the previous uploaded month. For the person\'s whole reach in the region, or one district.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'district_id' => $this->districtSchema('A district id from get_my_scope. Leave it out for everything the person reaches in the region.'),
                'month' => $this->monthSchema(),
                'segment' => $this->segmentSchema(),
                'region_id' => $this->regionSchema(),
            ],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return ['district_id' => $this->idRule(), 'month' => $this->monthRule(), 'segment' => $this->segmentRule(), 'region_id' => $this->idRule()];
    }

    public function allowedFields(): array
    {
        $headline = array_fill_keys([
            'this_month', 'against_3_month_average', 'previous_uploaded_month', 'change_on_previous_month', 'direction_on_previous_month',
            'same_month_last_year', 'change_on_last_year', 'direction_on_last_year', 'year_to_date', 'year_to_date_months',
            'average_3_months', 'efficiency', 'efficiency_move_points', 'efficiency_direction',
        ], true);
        $rank = ['*' => array_fill_keys(['district', 'rank_now', 'rank_previous_month'], true)];

        return self::placeFields() + [
            'enough_history' => true,
            'uploaded_months_in_series' => true,
            'previous_uploaded_month' => true,
            'district' => true,
            'headline' => ['sales' => $headline, 'billing' => $headline, 'collection' => $headline],
            'series' => ['*' => array_fill_keys(['month', 'sales', 'billing', 'collection', 'collection_ratio', 'customers', 'total_arrears', 'not_billed_share', 'estimated_share'], true)],
            'rank_movement' => ['sales' => $rank, 'billing' => $rank, 'collection' => $rank],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $district = $this->district($user, $arguments['district_id'] ?? null);
        $where = $this->where($user, $arguments, $district);
        $segment = $this->segment($arguments);

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        $trends = $this->trends->trends($user, $where['month'], $segment, $district?->id, $where['region_id']);
        $headline = [];

        foreach (array_keys(CommercialKpiService::KPIS) as $kpi) {
            $h = $trends['headline'][$kpi] ?? null;

            if (! $h) {
                continue;
            }

            $headline[$kpi] = [
                'this_month' => self::figure($kpi, $h['now']),
                'against_3_month_average' => $h['now_arrow'],
                'previous_uploaded_month' => self::figure($kpi, $h['previous']),
                'change_on_previous_month' => self::change($h['change']),
                'direction_on_previous_month' => $h['change_arrow'],
                'same_month_last_year' => self::figure($kpi, $h['last_year']),
                'change_on_last_year' => self::change($h['change_last_year']),
                'direction_on_last_year' => $h['last_year_arrow'],
                'year_to_date' => self::figure($kpi, $h['ytd']),
                'year_to_date_months' => $h['ytd_months'],
                'average_3_months' => self::figure($kpi, $h['average_3m']),
                'efficiency' => $h['has_target_view'] ? ($h['efficiency'] === null ? 'no target' : self::percent($h['efficiency'])) : null,
                'efficiency_move_points' => $h['efficiency_points'] === null ? null : ($h['efficiency_points'] > 0 ? '+' : '').number_format($h['efficiency_points'], 1).' pts',
                'efficiency_direction' => $h['efficiency_arrow'],
            ];
        }

        $series = array_slice($trends['series'] ?? [], -self::SERIES_MONTHS);

        return $this->place($where, $segment) + [
            'enough_history' => (bool) ($trends['enough'] ?? false),
            'uploaded_months_in_series' => count($series),
            'previous_uploaded_month' => self::monthLabel($trends['previous_month'] ?? null),
            'district' => $district?->district_name,
            'headline' => $headline,
            'series' => array_map(fn (array $point) => [
                'month' => self::monthLabel($point['month']),
                'sales' => self::figure('sales', $point['sales']),
                'billing' => self::figure('billing', $point['billing']),
                'collection' => self::figure('collection', $point['collection']),
                'collection_ratio' => self::ratio($point['collection_ratio']),
                'customers' => self::count($point['accounts']),
                'total_arrears' => self::money($point['owed']),
                'not_billed_share' => self::percent($point['unbilled_share']),
                'estimated_share' => self::percent($point['estimated_share']),
            ], $series),
            'rank_movement' => $this->rankMovement($user, $where, $segment, $trends['previous_month'] ?? null),
        ];
    }

    /** Rank now and at the previous uploaded month, per KPI, from rankingPeers() only (name and rank). */
    protected function rankMovement(User $user, array $where, string $segment, ?string $previous): ?array
    {
        if (! $previous) {
            return null;
        }

        $now = $this->rankings->rankingPeers($user, $where['month'], $where['region_id'], $segment);
        $before = $this->rankings->rankingPeers($user, $previous, $where['region_id'], $segment);
        $out = [];

        foreach ($now['kpis'] as $kpi => $block) {
            $earlier = array_column($before['kpis'][$kpi]['rows'] ?? [], 'rank', 'name');
            $out[$kpi] = array_map(fn (array $row) => [
                'district' => $row['name'],
                'rank_now' => $row['rank'],
                'rank_previous_month' => $earlier[$row['name']] ?? null,
            ], $block['rows']);
        }

        return $out === [] ? null : $out;
    }
}
