<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Money;
use App\Services\Commercial\Period;
use App\Services\Commercial\TrendService;

/** `chart.billing_vs_collection`: billing and collection month by month (TrendService::trends() series). */
class BillingVsCollectionChart extends CommercialSlot
{
    public const MAX_MONTHS = 24;

    public function __construct(CommercialScope $scope, GetMyScope $place, protected TrendService $trends)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'chart.billing_vs_collection';
    }

    public function description(): string
    {
        return 'A line chart of billing and collection over the uploaded months up to the month (default 12, at most 24), with the figures and collection ratio as a table.';
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema() + ['months' => ['type' => 'integer', 'minimum' => 3, 'maximum' => self::MAX_MONTHS]];
    }

    public function rules(): array
    {
        return $this->placeRules() + ['months' => ['nullable', 'integer', 'min:3', 'max:'.self::MAX_MONTHS]];
    }

    public function resolve(User $user, array $arguments): array
    {
        [$district, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $title = 'Billing and collection: '.$this->about($district, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $trends = $this->trends->trends($user, $where['month'], $segment, $district?->id, $where['region_id']);
        $series = array_slice($trends['series'] ?? [], -((int) ($arguments['months'] ?? 12)));

        return [
            'title' => $title,
            'kind' => 'chart',
            'chart' => [
                'type' => 'line',
                'labels' => array_map(fn (array $p) => Period::fromKey($p['month'])->format('M y'), $series),
                'series' => [
                    ['label' => 'Billing (GH¢)', 'values' => array_map(fn (array $p) => $p['billing'] === null ? null : (float) Money::cell($p['billing']), $series), 'color' => self::COLOURS['billing']],
                    ['label' => 'Collection (GH¢)', 'values' => array_map(fn (array $p) => $p['collection'] === null ? null : (float) Money::cell($p['collection']), $series), 'color' => self::COLOURS['collection']],
                ],
            ],
            'columns' => ['Month', 'Billing', 'Collection', 'Collection ratio'],
            'rows' => array_map(fn (array $p) => [
                CommercialTool::monthLabel($p['month']),
                CommercialTool::figure('billing', $p['billing']),
                CommercialTool::figure('collection', $p['collection']),
                CommercialTool::ratio($p['collection_ratio']),
            ], $series),
            'notes' => array_filter([$where['note'], 'Months that were not uploaded are left out.']),
            'row_count' => count($series),
        ];
    }
}
