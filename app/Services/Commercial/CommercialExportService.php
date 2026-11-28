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

    /** Rankings: only what RankingService::rankingPeers() gives (name, actual, target, efficiency, rank). */
    public function rankings(User $user, string $month, int|string|null $region): array
    {
        $ranking = app(RankingService::class)->rankingPeers($user, $month, $region);
        $tables = [];
        $count = 0;

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $rows = [];

            foreach ($ranking['kpis'][$key]['rows'] ?? [] as $row) {
                $rows[] = [$row['rank'] ?? 'No target', $row['name'], $this->number($key, $row['actual']), $this->number($key, $row['target']), $this->percent($row['efficiency'])];
            }

            $count = max($count, count($rows));
            $tables[] = ['title' => $label, 'headings' => ['Rank', 'District', $label.' ('.CommercialKpiService::UNITS[$key].')', 'Target this month', 'Efficiency %'], 'rows' => $rows];
        }

        return [
            'title' => 'Where the districts stand',
            'meta' => ['Region' => (string) $ranking['region_name'], 'Month' => Period::label(Period::fromKey($month)), 'Customers' => 'Private (611)'],
            'row_count' => $count,
            'notes' => [
                'Districts are ranked on Private efficiency: the actual against the monthly target (yearly target / 12).',
                'Districts with the same efficiency share a rank. A district without a target is listed by its actual only, without a rank.',
            ],
            'tables' => $tables,
            'file' => ['region' => (string) $ranking['region_name'], 'period' => $month],
        ];
    }

    /** A debtors list (ArrearsAgeService). Customer names are in the FILE only, never in the audit row. */
    public function debtors(User $user, string $month, string $segment, ?District $district, string $list, string $search): array
    {
        $arrears = app(ArrearsAgeService::class);
        $list = array_key_exists($list, ArrearsAgeService::LISTS) ? $list : 'all';
        $cap = (int) config('gwl.commercial_export_max_rows', 20000);
        $result = $arrears->exportRows($user, $month, $segment, $district?->id, $list, $search, $cap);
        $names = $this->scope->districts($user)->pluck('district_name', 'districts.id');
        $rows = [];

        foreach ($result['rows'] as $row) {
            $run = $row['months_in_arrears'];
            $rows[] = [
                $row['account_no'],
                $row['account_name'],
                ($names[$row['district_id']] ?? '').' '.$row['route_code'],
                $row['category_label'],
                $row['status_label'],
                \App\Services\Commercial\Vocabulary::METER_STATUSES[$row['meter_status']] ?? $row['meter_status'],
                Money::cell($row['balance']),
                Money::cell($row['last_bill']),
                $row['months_owed'] ?? '-',
                $row['last_pay_date'] ?? 'Never',
                $row['days'] ?? '-',
                ArrearsAgeService::BANDS[$row['band']],
                $run['needs_history'] ? 'Needs more months' : ($run['at_least'] ? $run['months'].' or more' : $run['months']),
            ];
        }

        return [
            'title' => ArrearsAgeService::LISTS[$list],
            'meta' => ['District' => $district?->district_name ?? 'Every district in reach', 'Month' => Period::label(Period::fromKey($month)), 'Customers' => Vocabulary::segmentLabel($segment)],
            'row_count' => $result['count'],
            'notes' => [
                'Owed means a balance above zero; customers in credit are not netted off.',
                'Days since last payment are counted to the end of the bill month. Months of bills owed = balance / the latest monthly bill.',
                'Months in arrears = consecutive uploaded months with a balance above zero.',
                'This file holds customer names and account numbers: keep it inside GWL.',
            ],
            'tables' => [[
                'title' => 'Debtors',
                'headings' => ['Account', 'Name', 'Route', 'Category', 'Status', 'Meter', 'Owed (GH¢)', 'Last bill (GH¢)', 'Months of bills owed', 'Last payment', 'Days since payment', 'Age band', 'Months in arrears'],
                'rows' => $rows,
            ]],
            'file' => ['region' => $district?->district_name ?? 'region', 'period' => $month],
        ];
    }

    /** The new customers list (CustomerGrowthService). */
    public function newCustomers(User $user, string $month, string $segment, ?District $district, string $window, string $search): array
    {
        $growth = app(CustomerGrowthService::class);
        $window = array_key_exists($window, CustomerGrowthService::WINDOWS) ? $window : 'month';
        $result = $growth->exportNew($user, $month, $segment, $district?->id, $window, $search, (int) config('gwl.commercial_export_max_rows', 20000));
        $names = $this->scope->districts($user)->pluck('district_name', 'districts.id');
        $rows = [];

        foreach ($result['rows'] as $row) {
            $rows[] = [
                $row['account_no'],
                $row['account_name'],
                ($names[$row['district_id']] ?? '').' '.$row['route_code'],
                $row['category_label'],
                Period::label(Period::fromKey($row['first_month'])),
                $row['not_yet_billed'] ? 'New, not yet billed' : Money::cell($row['billed']),
                Money::cell($row['paid']),
            ];
        }

        return [
            'title' => 'New customers',
            'meta' => ['District' => $district?->district_name ?? 'Every district in reach', 'Period' => CustomerGrowthService::WINDOWS[$window].' to '.Period::label(Period::fromKey($month)), 'Customers' => Vocabulary::segmentLabel($segment)],
            'row_count' => $result['count'],
            'notes' => [
                'A new customer is an account number that is in no earlier uploaded month of the region. The first uploaded month is the starting point and has no new customers.',
                'This file holds customer names and account numbers: keep it inside GWL.',
            ],
            'tables' => [[
                'title' => 'New customers',
                'headings' => ['Account', 'Name', 'Route', 'Category', 'First month', 'Billed so far (GH¢)', 'Paid so far (GH¢)'],
                'rows' => $rows,
            ]],
            'file' => ['region' => $district?->district_name ?? 'region', 'period' => $month],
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
