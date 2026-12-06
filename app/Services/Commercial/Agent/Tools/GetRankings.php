<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\RankingService;

/**
 * The districts of the person's own region ranked on efficiency (RankingService::rankingPeers(), the ONE deliberate
 * exception to district scoping): name, actual, target, efficiency and rank of the three KPIs, one group, one month or a
 * period. A district user learns nothing else about a peer.
 */
class GetRankings extends CommercialTool
{
    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected RankingService $rankings)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_rankings';
    }

    public function description(): string
    {
        return 'The districts of the region ranked on efficiency (actual against target) for sales, billing and collection: district name, actual, monthly target, efficiency and rank only, and where the person\'s own district stands. One group (private by default, mda, or all = Private + Government). One month, or a period with `from`. A district without a target is not ranked.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'month' => $this->monthSchema(),
                'from' => $this->monthSchema('Optional start of a period (YYYY-MM). The ranking then sums the uploaded months from..month.'),
                'segment' => $this->segmentSchema(),
                'region_id' => $this->regionSchema(),
            ],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return ['month' => $this->monthRule(), 'from' => $this->monthRule(), 'segment' => $this->segmentRule(), 'region_id' => $this->idRule()];
    }

    public function allowedFields(): array
    {
        return self::placeFields() + self::rankingFields();
    }

    public function run(User $user, array $arguments): array
    {
        $where = $this->where($user, $arguments);
        $segment = $this->segment($arguments);

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        $ranking = $this->rankings->rankingPeers($user, $where['month'], $where['region_id'], $segment, $arguments['from'] ?? null);

        return $this->place($where, $segment) + $this->presentRanking($ranking);
    }
}
