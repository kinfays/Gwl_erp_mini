<?php

namespace App\Services\Commercial\Agent\Tools;

use App\Models\District;
use App\Models\User;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\Format;
use App\Services\Commercial\Vocabulary;

/**
 * Sales, billing and collection of one district (or of everything the person reaches in the region) for one month, from
 * CommercialKpiService::overview()/district(); for a period (`from`), the Dashboard's cards from DashboardService. Figures are
 * written as the module writes them; nothing is added up here.
 */
class GetDistrictKpis extends CommercialTool
{
    public function __construct(
        CommercialScope $scope,
        CommercialKpiService $kpi,
        protected DashboardService $dashboard,
    ) {
        parent::__construct($scope, $kpi);
    }

    public function name(): string
    {
        return 'get_district_kpis';
    }

    public function description(): string
    {
        return 'Sales (m3), billing and collection (GH¢) with targets and efficiency for one district, or for everything the person reaches in the region when district_id is left out. One month by default: also last month, year to date, the collection ratio, customers, Total Arrears and billing quality, plus the month-by-month figures of the year. With `from`, the totals of the period of uploaded months from..month instead (the Dashboard cards).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'district_id' => $this->districtSchema('A district id from get_my_scope. Leave it out for the total of everything the person reaches in the region.'),
                'month' => $this->monthSchema(),
                'from' => $this->monthSchema('Optional start of a period (YYYY-MM, uploaded months only). The period runs from..month.'),
                'segment' => $this->segmentSchema(),
                'region_id' => $this->regionSchema(),
            ],
            'additionalProperties' => false,
        ];
    }

    public function rules(): array
    {
        return [
            'district_id' => $this->idRule(),
            'month' => $this->monthRule(),
            'from' => $this->monthRule(),
            'segment' => $this->segmentRule(),
            'region_id' => $this->idRule(),
        ];
    }

    public function allowedFields(): array
    {
        $kpi = array_fill_keys(['month', 'month_key', 'actual', 'monthly_target'], true);

        return self::placeFields() + [
            'has_targets' => true,
            'targets_set' => true,
            'collection_partial' => true,
            'gap_before' => true,
            'row' => self::rowFields(),
            'year_by_month' => ['*' => ['month' => true, 'uploaded' => true, 'sales' => $kpi, 'billing' => $kpi, 'collection' => $kpi]],
            'routes' => true,
            'period' => true,
            'period_months' => ['*' => true],
            'cards' => ['*' => ['label' => true, 'value' => true, 'compared' => true, 'detail' => true]],
            'notes' => ['*' => true],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $district = $this->district($user, $arguments['district_id'] ?? null);
        $where = $this->where($user, $arguments, $district);
        $segment = $this->segment($arguments);

        if (! $where['month']) {
            return $this->place($where, $segment);
        }

        if (! empty($arguments['from'])) {
            return $this->period($user, $where, $segment, (string) $arguments['from'], $district);
        }

        $hasTargets = Vocabulary::hasTargets($segment);

        if ($district) {
            $payload = $this->kpi->district($user, $district, $where['month'], $segment);
            $row = $payload['districts'][0] ?? null;
        } else {
            $payload = $this->kpi->overview($user, $where['month'], $segment, $where['region_id']);
            $row = $payload['total'];
        }

        $result = $this->place($where, $segment) + [
            'has_targets' => $hasTargets,
            'targets_set' => (bool) ($payload['targets_set'] ?? false),
            'collection_partial' => (bool) ($payload['collection_partial'] ?? false),
            'gap_before' => (bool) ($payload['gap_before'] ?? false),
            'row' => $row ? $this->presentRow($row, $hasTargets) : null,
        ];

        if ($district) {
            $result['year_by_month'] = array_map(function (array $point) {
                $out = ['month' => self::monthLabel($point['month']), 'uploaded' => $point['uploaded']];

                foreach (array_keys(CommercialKpiService::KPIS) as $kpi) {
                    $out[$kpi] = [
                        'actual' => self::figure($kpi, $point[$kpi]),
                        'monthly_target' => $point[$kpi.'_target'] === null ? null : self::figure($kpi, $point[$kpi.'_target']),
                    ];
                }

                return $out;
            }, $payload['series'] ?? []);
            $result['routes'] = count($payload['routes'] ?? []);
        }

        return $result;
    }

    /** The Dashboard cards of a period (DashboardService::period() + build()). */
    protected function period(User $user, array $where, string $segment, string $from, ?District $district): array
    {
        $period = $this->dashboard->period($where['months'], $from, $where['month']);
        $payload = $this->dashboard->build($user, $period, $segment, $where['region_id'], $district);

        if (! $payload) {
            return $this->place($where, $segment);
        }

        $notes = array_values(array_filter([$payload['skipped_text'], $payload['capped_text'], ...$payload['notes']]));

        if ($period['fell_back']) {
            array_unshift($notes, 'The start month asked for has not been uploaded, so this is '.$payload['period_label'].' only.');
        }

        return $this->place($where, $segment) + [
            'has_targets' => (bool) $payload['has_targets'],
            'targets_set' => (bool) $payload['targets_set'],
            'collection_partial' => (bool) $payload['collection_partial'],
            'period' => $payload['period_label'].($payload['place'] ? ', '.$payload['place'] : ', '.$payload['region_name']),
            'period_months' => array_map(fn ($key) => self::monthLabel($key), $payload['months']),
            'cards' => array_map(fn (array $card) => [
                'label' => $card['label'],
                'value' => match ($card['format']) {
                    'count' => self::count($card['value']),
                    'percent' => $card['value'] === null ? 'no target' : Format::percent($card['value']),
                    default => self::figure($card['format'], $card['value']),
                },
                'compared' => $card['comparison'] ?? $card['text'],
                'detail' => isset($card['comparison']) ? $card['text'] : null,
            ], $payload['cards']),
            'notes' => $notes,
        ];
    }
}
