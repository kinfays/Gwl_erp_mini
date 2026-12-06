<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\GetFlags;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialScope;

/** `table.routes_needing_attention`: the routes of one district that need attention (GetFlags, i.e. CommercialKpiService::district()). */
class RoutesNeedingAttentionTable extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected GetFlags $flags)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'table.routes_needing_attention';
    }

    public function description(): string
    {
        return 'A table of the routes of ONE district that need attention this month (route, kind, reason). district_id is required.';
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema();
    }

    public function rules(): array
    {
        return array_merge($this->placeRules(), ['district_id' => ['required', 'integer', 'min:1']]);
    }

    public function resolve(User $user, array $arguments): array
    {
        [$district, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $title = 'Routes needing attention: '.$this->about($district, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $result = $this->flags->run($user, array_filter([
            'district_id' => $district?->id, 'month' => $where['month'], 'segment' => $segment, 'region_id' => $where['region_id'],
        ]));
        $rows = array_map(fn (array $r) => [$r['route'], $r['kind'], $r['reason']], $result['routes_needing_attention'] ?? []);

        return [
            'title' => $title,
            'kind' => 'table',
            'columns' => ['Route', 'Kind', 'Why'],
            'rows' => $rows,
            'notes' => array_filter([$where['note'], 'A route is the district and its 4-digit code.']),
            'row_count' => count($rows),
        ];
    }
}
