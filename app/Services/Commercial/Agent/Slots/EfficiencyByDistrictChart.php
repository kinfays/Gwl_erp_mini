<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\Vocabulary;

/**
 * `chart.efficiency_by_district`: one KPI's efficiency per district of the region (CommercialKpiService::overview()). For people
 * who read the region only (DashboardService::readsRegion()): a district user has no peer figures besides the rankings.
 */
class EfficiencyByDistrictChart extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected CommercialKpiService $kpi, protected DashboardService $dashboard)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'chart.efficiency_by_district';
    }

    public function description(): string
    {
        return 'A bar chart of one KPI\'s efficiency (actual against target) per district of the region, with a 100% line, and the figures as a table. Argument kpi: sales, billing or collection (default collection).';
    }

    public function availableTo(User $user): bool
    {
        return $this->scope->canRead($user) && $this->dashboard->readsRegion($user);
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema(district: false) + ['kpi' => ['type' => 'string', 'enum' => array_keys(CommercialKpiService::KPIS)]];
    }

    public function rules(): array
    {
        return $this->placeRules(district: false) + ['kpi' => ['nullable', 'string', 'in:'.implode(',', array_keys(CommercialKpiService::KPIS))]];
    }

    public function resolve(User $user, array $arguments): array
    {
        abort_unless($this->availableTo($user), 403);
        [, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $kpi = $arguments['kpi'] ?? 'collection';
        $title = CommercialKpiService::KPIS[$kpi].' efficiency by district: '.$this->about(null, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        if (! Vocabulary::hasTargets($segment)) {
            return $this->nothing($title, ['note' => 'This customer group has no targets, so there is no efficiency.']);
        }

        $overview = $this->kpi->overview($user, $where['month'], $segment, $where['region_id']);
        $bars = [];
        $rows = [];

        foreach ($overview['districts'] as $row) {
            $v = $row['kpis'][$kpi];
            $bars[] = ['label' => $row['name'], 'value' => $v['efficiency'], 'text' => $v['target'] === null ? 'no target' : (CommercialTool::percent($v['efficiency']) ?? '—')];
            $rows[] = [
                $row['name'],
                CommercialTool::figure($kpi, $v['actual']),
                $v['target'] === null ? 'no target' : CommercialTool::figure($kpi, $v['target']),
                $v['target'] === null ? 'no target' : CommercialTool::percent($v['efficiency']),
            ];
        }

        $max = max(array_merge([100.0], array_map(fn ($b) => (float) $b['value'], $bars)));

        return [
            'title' => $title,
            'kind' => 'chart',
            'chart' => ['type' => 'bars', 'rows' => $bars, 'max' => $max, 'reference' => 100.0, 'color' => self::COLOURS['efficiency']],
            'columns' => ['District', 'Actual', 'Monthly target', 'Efficiency'],
            'rows' => $rows,
            'notes' => array_filter([$where['note']]),
            'row_count' => count($rows),
        ];
    }
}
