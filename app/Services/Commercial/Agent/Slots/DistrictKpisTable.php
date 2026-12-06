<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Commercial\Agent\Tools\GetDistrictComparison;
use App\Services\Commercial\Agent\Tools\GetDistrictKpis;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\CommercialScope;

/**
 * `table.district_kpis`: one row per district of the reach plus the total (GetDistrictComparison, i.e.
 * CommercialKpiService::overview()). A district user gets their own district only (GetDistrictKpis): never a peer's figures.
 */
class DistrictKpisTable extends CommercialSlot
{
    public function __construct(CommercialScope $scope, GetMyScope $place, protected GetDistrictComparison $comparison, protected GetDistrictKpis $kpis)
    {
        parent::__construct($scope, $place);
    }

    public function name(): string
    {
        return 'table.district_kpis';
    }

    public function description(): string
    {
        return 'A table of one month: per district (or the person\'s own district) sales, billing and collection with efficiency, collection ratio and Total Arrears, and the total.';
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema(district: false);
    }

    public function rules(): array
    {
        return $this->placeRules(district: false);
    }

    public function resolve(User $user, array $arguments): array
    {
        [, $where] = $this->locate($user, $arguments);
        $segment = $this->segment($arguments);
        $title = 'Districts: '.$this->about(null, $where, $segment);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $args = array_filter(['month' => $where['month'], 'segment' => $segment, 'region_id' => $where['region_id']]);
        $result = $this->comparison->run($user, $args);

        if (! empty($result['only_ranking'])) {
            $own = $this->kpis->run($user, $args)['row'] ?? null;
            $rows = $own ? [$own] : [];
            $total = null;
        } else {
            $rows = $result['districts'] ?? [];
            $total = $result['total'] ?? null;
        }

        $table = array_map(fn (array $row) => $this->line($row), $rows);

        if ($total) {
            $table[] = $this->line(['district' => 'Total'] + $total);
        }

        return [
            'title' => $title,
            'kind' => 'table',
            'columns' => ['District', 'Sales', 'Billing', 'Collection', 'Collection efficiency', 'Collection ratio', 'Total Arrears'],
            'rows' => $table,
            'notes' => array_filter([
                $where['note'],
                ! empty($result['collection_partial']) ? 'Collection of this month is incomplete (read before all payment parts were kept).' : null,
            ]),
            'row_count' => count($table),
        ];
    }

    protected function line(array $row): array
    {
        return [
            $row['district'],
            $row['kpis']['sales']['actual'],
            $row['kpis']['billing']['actual'],
            $row['kpis']['collection']['actual'],
            $row['kpis']['collection']['efficiency'],
            $row['collection_ratio'],
            $row['total_arrears'],
        ];
    }
}
