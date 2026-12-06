<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\InsightService;

/**
 * What needs attention: the Overview's "Things to look at" (InsightService::forOverview(), the same sentences and the same
 * thresholds as the screen) and, for one district, its routes needing attention (CommercialKpiService::district()). A route
 * is always written as district + code.
 */
class GetFlags extends CommercialTool
{
    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected InsightService $insights)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_flags';
    }

    public function description(): string
    {
        return 'What needs attention this month, as the Overview\'s "Things to look at" says it (efficiency below 85% of target, low collection ratio, customers not billed or billed on an estimate, months not uploaded, missing targets, Government arrears, NRW lines). With district_id, also that district\'s routes needing attention (lowest collection ratios, customers with no billing, collection far above billing). Each item has a tone: danger, warning or info.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'district_id' => $this->districtSchema('Optional district id from get_my_scope, for its routes needing attention.'),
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
        return self::placeFields() + [
            'things_to_look_at' => ['*' => ['tone' => true, 'text' => true]],
            'district' => true,
            'routes_needing_attention' => ['*' => ['route' => true, 'kind' => true, 'reason' => true]],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $district = $this->district($user, $arguments['district_id'] ?? null) ?? ($this->scope->ownDistrictId($user) ? $this->district($user, $this->scope->ownDistrictId($user)) : null);
        $where = $this->where($user, $arguments, $district);
        $segment = $this->segment($arguments);

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        $result = $this->place($where, $segment) + [
            'things_to_look_at' => array_map(
                fn (array $item) => ['tone' => $item['tone'], 'text' => $item['text']],
                $this->insights->forOverview($user, $where['month'], $segment, $where['region_id'])
            ),
        ];

        if ($district) {
            $attention = $this->kpi->district($user, $district, $where['month'], $segment)['attention'] ?? [];
            $result['district'] = $district->district_name;
            $result['routes_needing_attention'] = array_map(fn (array $item) => [
                'route' => $district->district_name.' '.$item['route_code'],
                'kind' => $item['kind'],
                'reason' => $item['reason'],
            ], $attention);
        }

        return $result;
    }
}
