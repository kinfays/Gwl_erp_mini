<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\Vocabulary;

/**
 * Every district side by side. People who read a whole region get the Districts table of CommercialKpiService::overview();
 * a district user gets ONLY RankingService::rankingPeers() (name, actual, target, efficiency, rank), never a peer's
 * customers, arrears, routes or ratios.
 */
class GetDistrictComparison extends CommercialTool
{
    public function __construct(
        CommercialScope $scope,
        CommercialKpiService $kpi,
        protected DashboardService $dashboard,
        protected RankingService $rankings,
    ) {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_district_comparison';
    }

    public function description(): string
    {
        return 'All districts of the region side by side for one month and group: actual, monthly target and efficiency of sales, billing and collection, the collection ratio, customers and Total Arrears, plus the region total. A person confined to one district gets only the ranking (name, actual, target, efficiency, rank) of the region\'s districts.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['month' => $this->monthSchema(), 'segment' => $this->segmentSchema(), 'region_id' => $this->regionSchema()],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return ['month' => $this->monthRule(), 'segment' => $this->segmentRule(), 'region_id' => $this->idRule()];
    }

    public function allowedFields(): array
    {
        return self::placeFields() + [
            'has_targets' => true,
            'targets_set' => true,
            'collection_partial' => true,
            'districts' => ['*' => self::rowFields()],
            'total' => self::rowFields(),
            'only_ranking' => true,
        ] + self::rankingFields();
    }

    public function run(User $user, array $arguments): array
    {
        $where = $this->where($user, $arguments);
        $segment = $this->segment($arguments);

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        if (! $this->dashboard->readsRegion($user)) {
            $ranking = $this->rankings->rankingPeers($user, $where['month'], $where['region_id'], $segment);

            return $this->place($where, $segment) + ['only_ranking' => true] + $this->presentRanking($ranking);
        }

        $overview = $this->kpi->overview($user, $where['month'], $segment, $where['region_id']);
        $hasTargets = Vocabulary::hasTargets($segment);

        return $this->place($where, $segment) + [
            'has_targets' => $hasTargets,
            'targets_set' => (bool) ($overview['targets_set'] ?? false),
            'collection_partial' => (bool) ($overview['collection_partial'] ?? false),
            'districts' => array_map(fn (array $row) => $this->presentRow($row, $hasTargets, false), $overview['districts']),
            'total' => $overview['total'] ? $this->presentRow($overview['total'], $hasTargets, false) : null,
        ];
    }
}
