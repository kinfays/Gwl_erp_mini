<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\GetForecast;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\RevenueForecastService;

/** `table.forecast`: the indicative billing and collection forecast (GetForecast, i.e. RevenueForecastService). */
class ForecastTable extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected GetForecast $forecast)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'table.forecast';
    }

    public function description(): string
    {
        return 'A table of the indicative billing and collection forecast for the next 1 to '.RevenueForecastService::MAX_HORIZON.' months (forecast, low, high), with the method and the months used. Never a target.';
    }

    public function argumentSchema(): array
    {
        return [
            'months_ahead' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RevenueForecastService::MAX_HORIZON],
            'district_id' => ['type' => 'integer'],
            'segment' => $this->placeSchema()['segment'],
            'region_id' => ['type' => 'integer'],
        ];
    }

    public function rules(): array
    {
        $rules = $this->placeRules();

        return [
            'months_ahead' => ['nullable', 'integer', 'min:1', 'max:'.RevenueForecastService::MAX_HORIZON],
            'district_id' => $rules['district_id'],
            'segment' => $rules['segment'],
            'region_id' => $rules['region_id'],
        ];
    }

    public function resolve(User $user, array $arguments): array
    {
        $result = $this->forecast->run($user, $arguments);
        $title = 'Indicative forecast: '.implode(', ', array_filter([$result['district'] ?? $result['region'] ?? null, $result['group'] ?? null]));
        $rows = [];
        $notes = [];

        foreach (['billing' => 'Billing', 'collection' => 'Collection'] as $key => $label) {
            $kpi = $result[$key] ?? null;

            if (! $kpi || ($kpi['status'] ?? null) !== 'ok') {
                $notes[] = $label.': not enough uploaded months for a forecast'.(isset($kpi['uploaded_months_needed']) ? ' ('.$kpi['uploaded_months_needed'].' needed)' : '').'.';

                continue;
            }

            foreach ($kpi['forecast'] as $point) {
                $rows[] = [$point['month'], $label, $point['forecast'], $point['low'], $point['high']];
            }

            if (! empty($kpi['months_left_out'])) {
                $notes[] = $label.': left out '.implode('; ', array_map(fn ($m) => $m['month'].' ('.$m['reason'].')', $kpi['months_left_out'])).'.';
            }
        }

        return [
            'title' => $title,
            'kind' => 'table',
            'columns' => ['Month', 'KPI', 'Forecast', 'Low', 'High'],
            'rows' => $rows,
            'notes' => array_merge([$result['indicative'] ?? RevenueForecastService::INDICATIVE, $result['method'] ?? null], $notes),
            'row_count' => count($rows),
        ];
    }
}
