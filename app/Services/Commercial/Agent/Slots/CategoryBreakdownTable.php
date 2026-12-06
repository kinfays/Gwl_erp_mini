<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;

/** `table.category_breakdown`: figures per service category, Private and Government (CommercialKpiService::breakdown()). */
class CategoryBreakdownTable extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected CommercialKpiService $kpi)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'table.category_breakdown';
    }

    public function description(): string
    {
        return 'A table of one month per service category (Private, then Government): customers, sales, billing, collection, collection ratio and Total Arrears, with each group\'s total.';
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema(segment: false);
    }

    public function rules(): array
    {
        return $this->placeRules(segment: false);
    }

    public function resolve(User $user, array $arguments): array
    {
        [$district, $where] = $this->locate($user, $arguments);
        $title = 'By service category: '.$this->about($district, $where);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $breakdown = $this->kpi->breakdown($user, $where['month'], $where['region_id'], $district?->id);

        if (! $breakdown) {
            return $this->nothing($title, $where);
        }

        $rows = [];

        foreach ($breakdown['blocks'] as $block) {
            foreach ($block['rows'] as $row) {
                $rows[] = $this->line($block['label'], $row['label'], $row);
            }

            $rows[] = $this->line($block['label'], 'Total', $block['total']);
        }

        return [
            'title' => $title,
            'kind' => 'table',
            'columns' => ['Group', 'Category', 'Customers', 'Sales', 'Billing', 'Collection', 'Collection ratio', 'Total Arrears'],
            'rows' => $rows,
            'notes' => array_filter([$where['note'], 'Categories that are not counted are in no figure.']),
            'row_count' => count($rows),
        ];
    }

    protected function line(string $group, string $label, array $cells): array
    {
        return [
            $group,
            $label,
            CommercialTool::count($cells['accounts']),
            CommercialTool::figure('sales', $cells['sales']),
            CommercialTool::figure('billing', $cells['billing']),
            CommercialTool::figure('collection', $cells['collection']),
            CommercialTool::ratio($cells['collection_ratio']),
            CommercialTool::money($cells['owed']),
        ];
    }
}
