<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\GetDistrictKpis;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;

/** `kpi.cards`: the key figures of one month (GetDistrictKpis, i.e. CommercialKpiService::district()/overview()). */
class KpiCards extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected GetDistrictKpis $kpis)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'kpi.cards';
    }

    public function description(): string
    {
        return 'Key figures of one month as cards: sales, billing and collection with target and efficiency, collection ratio, Total Arrears and customers. For the whole reach or one district.';
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema();
    }

    public function rules(): array
    {
        return $this->placeRules();
    }

    public function resolve(User $user, array $arguments): array
    {
        [$district, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $title = 'Key figures: '.$this->about($district, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $result = $this->kpis->run($user, array_filter([
            'district_id' => $district?->id, 'month' => $where['month'], 'segment' => $segment, 'region_id' => $where['region_id'],
        ]));
        $row = $result['row'] ?? null;

        if (! $row) {
            return $this->nothing($title, $where);
        }

        $cards = [];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $kpi = $row['kpis'][$key];
            $cards[] = [
                'label' => $label,
                'value' => $kpi['actual'] ?? '—',
                'detail' => $kpi['monthly_target'] === null ? null : 'Target '.$kpi['monthly_target'].' · Efficiency '.($kpi['efficiency'] ?? '—'),
            ];
        }

        $cards[] = ['label' => 'Collection ratio', 'value' => $row['collection_ratio'] ?? '—', 'detail' => $row['collection_ratio_meaning']];
        $cards[] = ['label' => 'Total Arrears', 'value' => $row['total_arrears'] ?? '—', 'detail' => $row['accounts_in_arrears'] === null ? null : $row['accounts_in_arrears'].' accounts in arrears'];
        $cards[] = ['label' => 'Customers', 'value' => $row['customers'] ?? '—', 'detail' => $row['disconnected_accounts'] === null ? null : $row['disconnected_accounts'].' disconnected'];

        return [
            'title' => $title,
            'kind' => 'cards',
            'cards' => $cards,
            'notes' => array_filter([
                $where['note'],
                ! empty($result['collection_partial']) ? 'Collection of this month is incomplete (read before all payment parts were kept).' : null,
            ]),
            'row_count' => count($cards),
        ];
    }
}
