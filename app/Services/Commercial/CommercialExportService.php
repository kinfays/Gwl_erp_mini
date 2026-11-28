<?php

namespace App\Services\Commercial;

use App\Models\District;
use App\Models\User;

/**
 * Builds the Commercial downloads as the titled-tables array the shared App\Exports\Shared\TitledReportExport (Excel) and the
 * shared PDF page `exports.report-pdf` write (docs/23-module-commercial.md). It only lays out what the services computed:
 * CommercialKpiService (overview, district page), RankingService::rankingPeers() (rankings), ArrearsAgeService and
 * CustomerGrowthService (the customer lists). Money and volumes go out as number cells; a missing figure is "-", never 0.
 */
class CommercialExportService
{
    public function __construct(
        protected CommercialKpiService $kpi,
        protected CommercialScope $scope,
    ) {}

    public function overview(User $user, string $month, string $segment, int|string|null $region): array
    {
        $overview = $this->kpi->overview($user, $month, $segment, $region);
        $context = $this->kpi->context($user, $region);

        return [
            'title' => 'Commercial overview by district',
            'meta' => ['Region' => (string) $context['region_name'], 'Month' => Period::label(Period::fromKey($month)), 'Customers' => Vocabulary::segmentLabel($overview['segment'])],
            'row_count' => count($overview['districts']),
            'notes' => $this->notes($overview['has_targets']),
            'tables' => [$this->districtTable('Districts', $overview)],
            'file' => ['region' => (string) $context['region_name'], 'period' => $month],
        ];
    }

    public function district(User $user, District $district, string $month, string $segment): array
    {
        $payload = $this->kpi->district($user, $district, $month, $segment);
        $row = $payload['districts'][0];
        $targets = $payload['has_targets'];

        $kpiRows = [];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $values = $row['kpis'][$key];
            $kpiRows[] = array_merge(
                [$label, $this->number($key, $values['actual'])],
                $targets ? [$this->number($key, $values['target']), $this->percent($values['efficiency'])] : [],
                [$this->number($key, $values['ytd_actual'])],
                $targets ? [$this->number($key, $values['ytd_target']), $this->percent($values['ytd_efficiency'])] : [],
            );
        }

        $routeRows = [];

        foreach ($payload['routes'] as $route) {
            $f = $route['figures'];
            $routeRows[] = [
                $district->district_name.' '.$route['route_code'],
                (string) $route['route_code'],
                $f['accounts'],
                Volume::cell($f['sales']),
                Money::cell($f['billing']),
                Money::cell($f['collection']),
                $route['collection_ratio'] === null ? '-' : round($route['collection_ratio'] * 100, 1),
                $this->percent($route['share']),
                Money::cell($f['owed']),
            ];
        }

        $district->loadMissing('region');

        return [
            'title' => 'Commercial figures of a district',
            'meta' => ['District' => $district->district_name, 'Region' => (string) $district->region?->region_name, 'Month' => Period::label(Period::fromKey($month)), 'Customers' => Vocabulary::segmentLabel($payload['segment'])],
            'row_count' => count($routeRows),
            'notes' => array_merge($this->notes($targets), ['A route is the district and its code: the same code in another district is another route.', 'Routes have no targets, so no efficiency.']),
            'tables' => [
                [
                    'title' => 'Month and year to date',
                    'headings' => array_merge(['Figure', 'This month'], $targets ? ['Target this month', 'Efficiency %'] : [], ['Year to date'], $targets ? ['Target to date', 'Efficiency to date %'] : []),
                    'rows' => $kpiRows,
                ],
                [
                    'title' => 'Routes',
                    'headings' => ['Route', 'Code', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', 'Collected per GH¢ 100 billed', 'Share of billing %', 'Owed (GH¢)'],
                    'rows' => $routeRows,
                ],
            ],
            'file' => ['region' => $district->district_name, 'period' => $month],
        ];
    }

    /** The districts table of an overview payload (also the rankings' and trends' layout). */
    protected function districtTable(string $title, array $overview): array
    {
        $targets = $overview['has_targets'];
        $rows = [];

        foreach (array_merge($overview['districts'], [$overview['total'] + ['name' => 'Total']]) as $row) {
            if (! $row['has_figures']) {
                $rows[] = [$row['name'], 'No figures this month'];

                continue;
            }

            $line = [$row['name'], $row['figures']['accounts']];

            foreach (array_keys(CommercialKpiService::KPIS) as $key) {
                $values = $row['kpis'][$key];
                $line[] = $this->number($key, $values['actual']);

                if ($targets) {
                    $line[] = $this->number($key, $values['target']);
                    $line[] = $this->percent($values['efficiency']);
                }
            }

            $line[] = $row['collection_ratio'] === null ? '-' : round($row['collection_ratio'] * 100, 1);
            $rows[] = $line;
        }

        $headings = ['District', 'Customers'];

        foreach (['Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)'] as $heading) {
            $headings[] = $heading;

            if ($targets) {
                $headings[] = $heading.' target';
                $headings[] = 'Efficiency %';
            }
        }

        $headings[] = 'Collected per GH¢ 100 billed';

        return ['title' => $title, 'headings' => $headings, 'rows' => $rows];
    }

    /** @return list<string> */
    protected function notes(bool $targets): array
    {
        return array_values(array_filter([
            'Private means service category 611 only; Others is every other category.',
            $targets ? 'Targets are for Private customers only. The monthly target is the yearly target divided by 12; efficiency is the actual against it.' : 'Targets and efficiency are for Private customers only, so this view shows actual figures and ratios.',
            'Sales are the volume billed (m3); billing is the Month Total; collection is Paid This Month.',
            '"-" means no figure (not zero).',
        ]));
    }

    protected function number(string $kpi, string|int|null $value): float|string
    {
        return $kpi === 'sales' ? ($value === null ? '-' : Volume::cell($value)) : ($value === null ? '-' : Money::cell((int) $value));
    }

    protected function percent(?float $value): float|string
    {
        return $value === null ? '-' : $value;
    }
}
