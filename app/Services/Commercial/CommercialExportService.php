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
            'notes' => array_merge($this->notes($overview['segment']), ($overview['collection_partial'] ?? false) ? ['This month\'s collection excludes prior-month and offset payments (it was read before they were kept).'] : []),
            'tables' => array_merge(
                [$this->districtTable('Districts', $overview)],
                ($grid = $this->kpi->groupGrid($user, $month, $region)) ? $this->groupTables($grid) : [],
                ($breakdown = $this->kpi->breakdown($user, $month, $region)) ? [$this->breakdownTable($breakdown)] : [],
            ),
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
                $targets ? [$this->number($key, $values['ytd_target']), $this->percent($values['ytd_efficiency']), $this->number($key, $values['year_target']), $this->percent($values['year_share'])] : [],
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
            'notes' => array_merge($this->notes($payload['segment']), ['A route is the district and its code: the same code in another district is another route.', 'Routes have no targets, so no efficiency.']),
            'tables' => array_merge([
                [
                    'title' => 'Month and year to date',
                    'headings' => array_merge(['Figure', 'This month'], $targets ? [$this->targetWord($payload['segment']).' this month', 'Efficiency %'] : [], ['Year to date'], $targets ? ['Target to date', 'Efficiency to date %', 'Year\'s target (x12)', 'Of the year\'s target %'] : []),
                    'rows' => $kpiRows,
                ],
                $this->districtGroupTable($user, $district, $month),
                [
                    'title' => 'Routes',
                    'headings' => ['Route', 'Code', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', 'Collection ratio %', 'Share of billing %', 'Owed (GH¢)'],
                    'rows' => $routeRows,
                ],
            ], $payload['breakdown'] ? [$this->breakdownTable($payload['breakdown'])] : []),
            'file' => ['region' => $district->district_name, 'period' => $month],
        ];
    }

    /** Rankings: only what RankingService::rankingPeers() gives (name, actual, target, efficiency, rank). */
    public function rankings(User $user, string $month, int|string|null $region, ?string $group = null): array
    {
        $ranking = app(RankingService::class)->rankingPeers($user, $month, $region, $group);
        $groupLabel = RankingService::GROUPS[$ranking['group']];
        $tables = [];
        $count = 0;

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $rows = [];

            foreach ($ranking['kpis'][$key]['rows'] ?? [] as $row) {
                $rows[] = [$row['rank'] ?? 'No target', $row['name'], $this->number($key, $row['actual']), $this->number($key, $row['target']), $this->percent($row['efficiency'])];
            }

            $count = max($count, count($rows));
            $tables[] = ['title' => $label, 'headings' => ['Rank', 'District', $label.', '.$groupLabel.' ('.CommercialKpiService::UNITS[$key].')', 'Target this month', 'Efficiency %'], 'rows' => $rows];
        }

        return [
            'title' => 'Where the districts stand',
            'meta' => ['Region' => (string) $ranking['region_name'], 'Month' => Period::label(Period::fromKey($month)), 'Ranked on' => $ranking['group'] === Vocabulary::ALL ? 'Total (Private + Government (MDAs))' : Vocabulary::segmentLabel($ranking['group'])],
            'row_count' => $count,
            'notes' => [
                'Districts are ranked on '.$groupLabel.' efficiency: the actual against the month\'s target (one monthly value for every month of the year).'.($ranking['group'] === Vocabulary::ALL ? ' Total = Private + Government; Others is not included.' : ''),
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
                Vocabulary::METER_STATUSES[$row['meter_status']] ?? $row['meter_status'],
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

    /** The category breakdown (CommercialKpiService::breakdown()), laid out like the company report: three blocks and a report total. */
    protected function breakdownTable(array $breakdown): array
    {
        $line = fn (string $label, string $code, array $c) => [
            $label,
            $code,
            $c['accounts'],
            Volume::cell($c['sales']),
            Money::cell($c['billing']),
            Money::cell($c['collection']),
            $c['collection_ratio'] === null ? '-' : round($c['collection_ratio'] * 100, 2),
            Money::cell($c['owed']),
            Money::cell($c['closing']),
        ];
        $rows = [];

        foreach ($breakdown['blocks'] as $block) {
            foreach ($block['rows'] as $row) {
                $rows[] = $line($row['label'], $row['code'], $row);
            }

            $rows[] = $line(strtoupper($block['label']).' TOTAL', '', $block['total']);
        }

        $rows[] = $line('REPORT TOTAL', '', $breakdown['total']);

        return [
            'title' => 'By category',
            'headings' => ['Category', 'Code', 'Customers', 'Volume (m3)', 'Billing (GH¢)', 'Collection (GH¢)', 'Collection ratio %', 'Owed (GH¢)', 'Closing balance (GH¢)'],
            'rows' => $rows,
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
                $headings[] = $heading.' '.strtolower($this->targetWord($overview['segment'])).' a month';
                $headings[] = ($overview['segment'] === Vocabulary::ALL ? 'Total efficiency' : 'Efficiency').' %';
            }
        }

        $headings[] = 'Collection ratio %';

        return ['title' => $title, 'headings' => $headings, 'rows' => $rows];
    }

    /**
     * Private | Government | Total tables, one per KPI (CommercialKpiService::groupGrid()): actual, monthly target and
     * efficiency of each district and the region total. Total is Private + Government; Others never appears.
     *
     * @return list<array>
     */
    protected function groupTables(array $grid): array
    {
        $tables = [];
        $labels = ['private' => 'Private', 'mda' => 'Government (MDAs)', 'all' => 'Total'];

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $headings = ['District'];

            foreach ($labels as $segment => $name) {
                array_push($headings, $name.' actual', $name.' target a month', $name.' efficiency %');
            }

            $rows = [];

            foreach ($grid['kpis'][$key] as $row) {
                $line = [$row['name']];

                foreach (array_keys($labels) as $segment) {
                    $cell = $row['cells'][$segment];
                    array_push($line, $this->number($key, $cell['actual']), $this->number($key, $cell['target']), $this->percent($cell['efficiency']));
                }

                $rows[] = $line;
            }

            $tables[] = ['title' => $label.' by group ('.CommercialKpiService::UNITS[$key].')', 'headings' => $headings, 'rows' => $rows];
        }

        return $tables;
    }

    /** One district's Private | Government | Total figures for the month (three CommercialKpiService::district() payloads). */
    protected function districtGroupTable(User $user, District $district, string $month): array
    {
        $labels = ['private' => 'Private', 'mda' => 'Government (MDAs)', 'all' => 'Total'];
        $rows = [];
        $payloads = [];

        foreach (array_keys($labels) as $segment) {
            $payloads[$segment] = $this->kpi->district($user, $district, $month, $segment)['districts'][0] ?? null;
        }

        foreach (CommercialKpiService::KPIS as $key => $label) {
            $line = [$label];

            foreach (array_keys($labels) as $segment) {
                $values = $payloads[$segment]['kpis'][$key] ?? null;
                array_push($line,
                    $this->number($key, $values ? ($segment === Vocabulary::ALL ? $values['measured'] : $values['actual']) : null),
                    $this->number($key, $values['target'] ?? null),
                    $this->percent($values['efficiency'] ?? null),
                );
            }

            $rows[] = $line;
        }

        $headings = ['Figure'];

        foreach ($labels as $name) {
            array_push($headings, $name.' actual', $name.' target a month', $name.' efficiency %');
        }

        return ['title' => 'By group (Total = Private + Government)', 'headings' => $headings, 'rows' => $rows];
    }

    /** "Target", or "Total target" on the All view. */
    protected function targetWord(string $segment): string
    {
        return $segment === Vocabulary::ALL ? 'Total target' : 'Target';
    }

    /** @return list<string> */
    protected function notes(string $segment): array
    {
        return array_values(array_filter([
            'Customers are grouped as in the company\'s Revenue Summary Report By Category: Private, Government (MDAs) and Others (All is the three together).',
            match ($segment) {
                Vocabulary::OTHERS => 'Others has no targets and no efficiency, so this view shows actual figures and ratios.',
                Vocabulary::ALL => 'All shows every customer, Others included. Its target and efficiency are the Total (Private + Government); Others is not included in them.',
                default => 'Each district has one monthly target per figure and group for the year: the target of every month. The year\'s target is that value x 12. Efficiency is the actual against the month\'s target.',
            },
            'Total = Private + Government (MDAs), only when both targets exist.',
            'Sales are the volume billed (m3); billing is the Month Total; collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment).',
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
