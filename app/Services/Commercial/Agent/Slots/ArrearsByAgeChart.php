<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Money;

/** `chart.arrears_by_age`: Total Arrears by days since the last payment (ArrearsAgeService::districtSummary()). */
class ArrearsByAgeChart extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected ArrearsAgeService $arrears)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'chart.arrears_by_age';
    }

    public function description(): string
    {
        return 'A bar chart of Total Arrears by days since the last payment, with the amounts and accounts as a table.';
    }

    public function availableTo(User $user): bool
    {
        return $this->scope->seesCustomers($user);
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
        abort_unless($this->scope->seesCustomers($user), 403);
        [$district, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $title = 'Arrears by days since payment: '.$this->about($district, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $total = $this->arrears->districtSummary($user, $where['month'], $segment, $district?->id, $where['region_id'])['total'] ?? null;

        if (! $total) {
            return $this->nothing($title, $where);
        }

        $rows = [];
        $bars = [];

        foreach (ArrearsAgeService::BANDS as $key => $label) {
            $owed = $total['bands'][$key];
            $bars[] = ['label' => $label, 'value' => $owed === null ? null : (float) Money::cell($owed), 'text' => CommercialTool::money($owed) ?? '—'];
            $rows[] = [$label, CommercialTool::money($owed), CommercialTool::count($total['band_accounts'][$key])];
        }

        $rows[] = ['Total Arrears', CommercialTool::money($total['owed']), CommercialTool::count($total['owing'])];

        return [
            'title' => $title,
            'kind' => 'chart',
            'chart' => ['type' => 'bars', 'rows' => $bars, 'max' => max(array_map(fn ($b) => (float) $b['value'], $bars) ?: [0]), 'color' => self::COLOURS['arrears']],
            'columns' => ['Days since payment', 'Total Arrears', 'Accounts in arrears'],
            'rows' => $rows,
            'notes' => array_filter([$where['note'], 'Total Arrears is the sum of balances above zero; credits are not netted off.']),
            'row_count' => count($rows),
        ];
    }
}
