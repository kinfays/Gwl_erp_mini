<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\RevenueForecastService;

/**
 * An indicative billing and collection forecast (RevenueForecastService, the only forecast): a straight line through the
 * uploaded months with a deliberately wide range. Indicative, never a target; months used, left out and why are listed.
 */
class GetForecast extends CommercialTool
{
    public function __construct(CommercialScope $scope, CommercialKpiService $kpi, protected RevenueForecastService $forecasts)
    {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_forecast';
    }

    public function description(): string
    {
        return 'An indicative forecast of billing and collection (GH¢) for the next 1 to 6 months after the latest uploaded month, for the person\'s reach in the region or one district: a straight-line trend through the uploaded months with a low-high range. It needs at least '.RevenueForecastService::minMonths().' uploaded months. Always say it is indicative, not a target, and give the range.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'months_ahead' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RevenueForecastService::MAX_HORIZON, 'description' => 'How many months ahead (default 3).'],
                'district_id' => $this->districtSchema('Optional district id from get_my_scope.'),
                'segment' => $this->segmentSchema(),
                'region_id' => $this->regionSchema(),
            ],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return [
            'months_ahead' => ['nullable', 'integer', 'min:1', 'max:'.RevenueForecastService::MAX_HORIZON],
            'district_id' => $this->idRule(),
            'segment' => $this->segmentRule(),
            'region_id' => $this->idRule(),
        ];
    }

    public function allowedFields(): array
    {
        $kpi = [
            'status' => true,
            'months_used' => ['*' => true],
            'months_left_out' => ['*' => ['month' => true, 'reason' => true]],
            'months_not_uploaded' => ['*' => true],
            'uploaded_months_needed' => true,
            'trend_per_month' => true,
            'typical_miss' => true,
            'forecast' => ['*' => ['month' => true, 'forecast' => true, 'low' => true, 'high' => true]],
        ];

        return [
            'status' => true, 'region' => true, 'district' => true, 'group' => true, 'latest_uploaded_month' => true,
            'method' => true, 'indicative' => true, 'seasonality' => true,
            'billing' => $kpi, 'collection' => $kpi,
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $district = $this->district($user, $arguments['district_id'] ?? null);
        $segment = $this->segment($arguments);
        $result = $this->forecasts->forecast($user, $segment, (int) ($arguments['months_ahead'] ?? 3), $district, $arguments['region_id'] ?? null);
        $place = $this->where($user, $arguments, $district);

        $out = [
            'status' => $result['status'],
            'region' => $place['region_name'],
            'district' => $district?->district_name,
            'group' => $this->place($place, $segment)['group'],
            'latest_uploaded_month' => self::monthLabel($result['latest_month']),
            'method' => $result['method'],
            'indicative' => $result['indicative'],
            'seasonality' => $result['seasonality'],
        ];

        foreach ($result['kpis'] as $kpi => $values) {
            $out[$kpi] = [
                'status' => $values['status'],
                'months_used' => array_map(fn ($m) => self::monthLabel($m), $values['months_used']),
                'months_left_out' => array_map(fn ($e) => ['month' => self::monthLabel($e['month']), 'reason' => $e['reason']], $values['months_excluded']),
                'months_not_uploaded' => array_map(fn ($m) => self::monthLabel($m), $values['gaps']),
                'uploaded_months_needed' => $values['needed'],
                'trend_per_month' => $values['slope_per_month'] === null ? null : ($values['slope_per_month'] >= 0 ? '+' : '-').self::money(abs($values['slope_per_month'])),
                'typical_miss' => self::money($values['typical_miss']),
                'forecast' => array_map(fn ($p) => [
                    'month' => self::monthLabel($p['month']),
                    'forecast' => self::money($p['forecast']),
                    'low' => self::money($p['low']),
                    'high' => self::money($p['high']),
                ], $values['points']),
            ];
        }

        return $out;
    }
}
