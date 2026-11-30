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

    /**
     * Non-revenue water (NrwService::report()) laid out for a download: the month's district table with the region total, and
     * the 12-month trend of the region and of each district. The ONE layout of an NRW export, used by Commercial and by
     * Distribution: it only prints the keys the payload carries, so the Distribution payload (money and the estimated share
     * removed by NrwService) can never print them. Figures stay number cells; a missing one is "-"; names and statuses are text.
     */
    public function nrw(array $report): array
    {
        $money = (bool) $report['money'] && $report['reach'] === NrwService::REACH_COMMERCIAL;
        $estimated = (bool) $report['estimated'] && $report['reach'] === NrwService::REACH_COMMERCIAL;
        $vol = fn ($value) => $value === null ? '-' : Volume::cell($value);
        $pct = fn ($value) => $value === null ? '-' : $value;
        $headings = array_merge(['District', 'Status', 'Supplied (m3)', 'Billed, all customers (m3)', 'NRW (m3)', 'NRW %', 'Billed per 100 m3 supplied'],
            $estimated ? ['Estimated bills %'] : [],
            $money ? ['Average billed rate (GH¢ per m3)', 'Value of water lost (GH¢, indicative)'] : [],
            ['Note']);
        $line = function (string $name, array $cell, string $status) use ($vol, $pct, $money, $estimated) {
            $note = array_values(array_filter([
                $cell['status'] !== NrwService::OK && isset(NrwService::STATUS_REASONS[$cell['status']]) ? NrwService::STATUS_REASONS[$cell['status']] : null,
                ($cell['negative'] ?? false) ? NrwService::NEGATIVE_NOTE : null,
            ]));

            return array_merge(
                [$name, $status, $vol($cell['supplied_m3']), $vol($cell['billed_m3']), $vol($cell['nrw_m3']), $pct($cell['nrw_pct']), $pct($cell['billed_per_100_supplied'])],
                $estimated ? [$pct($cell['estimated_share'] ?? null)] : [],
                $money ? [($cell['billed_rate'] ?? null) === null ? '-' : Money::cell($cell['billed_rate']), ($cell['value_lost'] ?? null) === null ? '-' : Money::cell($cell['value_lost'])] : [],
                [implode(' ', $note)],
            );
        };

        $rows = [];

        foreach ($report['rows'] as $row) {
            $rows[] = $line($row['name'], $row, NrwService::STATUS_LABELS[$row['status']]);
        }

        if ($report['total']) {
            $rows[] = $line('Region total ('.$report['total']['ok_count'].' of '.$report['total']['count'].' districts OK)', $report['total'], $report['total']['ok_count'] > 0 ? 'Total of OK districts' : 'No OK district');
        }

        $trend = [];
        $names = collect($report['rows'])->pluck('name', 'district_id');

        foreach ($report['trend']['region'] ?? [] as $point) {
            $trend[] = ['Region (OK districts)', Period::label(Period::fromKey($point['month'])), $pct($point['nrw_pct']), $vol($point['nrw_m3']), $pct($point['rolling_pct']), (string) ($point['reason'] ?? '')];
        }

        foreach ($report['trend']['districts'] ?? [] as $id => $points) {
            foreach ($points as $point) {
                $trend[] = [(string) $names->get($id, ''), Period::label(Period::fromKey($point['month'])), $pct($point['nrw_pct']), $vol($point['nrw_m3']), $pct($point['rolling_pct']), (string) ($point['reason'] ?? '')];
            }
        }

        return [
            'title' => 'Non-revenue water (NRW), indicative',
            'meta' => ['Region' => (string) $report['region_name'], 'Month' => $report['month'] ? Period::label(Period::fromKey($report['month'])) : '-'],
            'row_count' => count($rows) + count($trend),
            'notes' => array_merge([
                NrwService::INDICATIVE,
                'Supplied is the Supply Input Volume recorded in Distribution (Final - Initial). Billed is the volume billed to ALL customers (Private, Government (MDAs) and Others).',
                'NRW = supplied - billed; NRW % = NRW / supplied. "-" means no figure (not zero). A negative NRW is shown as it is: check meters or timing.',
                'The region total adds the OK districts only. Months that are not OK are gaps in the trend. There is no NRW target.',
            ], $estimated ? ['Estimated bills % is the share of customers whose bill was estimated (as on Trends): a high share means the billed side is itself uncertain.'] : [],
                $money ? ['Value of water lost = NRW (m3) x the average billed rate (billing for the period / billed m3, all customers), only when NRW and billed are above zero.'] : []),
            'tables' => [
                ['title' => 'Districts', 'headings' => $headings, 'rows' => $rows],
                ['title' => 'Trend (12 months)', 'headings' => ['District', 'Month', 'NRW %', 'NRW (m3)', '3-month rolling NRW %', 'Why there is no figure'], 'rows' => $trend],
            ],
            'file' => ['region' => (string) $report['region_name'], 'period' => (string) $report['month']],
        ];
    }

    /** Literal colours of the Dashboard PDF (Dompdf has no CSS variables). */
    public const DASHBOARD_PDF_COLOURS = ['billing' => '#1f5fa8', 'collection' => '#d9770b', 'others' => '#6b7a8c', 'bars' => '#1f5fa8', 'efficiency' => '#d9770b'];

    /**
     * The Dashboard (DashboardService::build(), the SAME payload the screen shows, for the same viewer) laid out for its A4
     * landscape PDF: every word and every written-out figure is here, the view `exports.commercial-dashboard-pdf` only places
     * these arrays. Charts are inline SVG drawn by DashboardChartSvg from the payload's numbers; heat colours come from
     * CommercialKpiService::RATIO_BANDS like the screen's. Keys a viewer may not see (arrears ages without
     * commercial.view_customers, efficiency by district for a district user) are absent from the payload, so never printed.
     */
    public function dashboard(array $d, \DateTimeInterface $generatedAt): array
    {
        $c = self::DASHBOARD_PDF_COLOURS;
        $place = $d['place'] ?? $d['region_name'];
        $cards = [];

        foreach ($d['cards'] as $card) {
            $change = $card['change'];
            $good = $change !== null && $change != 0 && (($change > 0) === $card['up_is_good']);
            $cards[] = [
                'label' => $card['label'],
                'value' => match ($card['format']) {
                    'percent' => Format::percent($card['value']),
                    'count' => Format::compact('count', $card['value']),
                    default => Format::compact($card['format'], $card['value']),
                },
                'arrow' => $change === null ? '' : ($change > 0 ? '▲ ' : ($change < 0 ? '▼ ' : '= ')).number_format(abs($change), 1).($card['change_unit'] === 'pts' ? ' pts' : '%'),
                'arrow_colour' => $change === null || $change == 0 ? '#6b7280' : ($good ? '#15803d' : '#b91c1c'),
                'text' => $card['text'],
                'comparison' => $card['comparison'] ?? null,
                'icon' => $card['icon'] ? $this->iconUri($card['icon']) : null,
            ];
        }

        $chart = $d['chart'];
        $series = [
            ['label' => 'Billing', 'values' => $chart['billing'], 'pesewas' => $chart['billing_pesewas'], 'color' => $c['billing'], 'fill' => true],
            ['label' => 'Collection', 'values' => $chart['collection'], 'pesewas' => $chart['collection_pesewas'], 'color' => $c['collection']],
        ];

        if ($chart['has_targets']) {
            $series[] = ['label' => 'Billing '.$chart['target_label'], 'values' => $chart['billing_target'], 'pesewas' => $chart['billing_target_pesewas'], 'color' => $c['billing'], 'dashed' => true];
            $series[] = ['label' => 'Collection '.$chart['target_label'], 'values' => $chart['collection_target'], 'pesewas' => $chart['collection_target_pesewas'], 'color' => $c['collection'], 'dashed' => true];
        }

        // The chart's numbers written out under it (a line chart cannot carry every value legibly).
        $trendTable = [
            'headings' => array_merge(['GH¢'], array_map(fn ($key) => Period::fromKey($key)->format('M y'), $chart['months'])),
            'rows' => array_map(fn ($s) => array_merge([$s['label']], array_map(fn ($v) => $v === null ? '-' : Format::compact('billing', $v), $s['pesewas'])), $series),
        ];

        $groupColours = [$c['billing'], $c['collection'], $c['others']];
        $groups = [];
        $slices = [];

        foreach ($d['groups']['rows'] as $i => $row) {
            $groups[] = [
                'colour' => $groupColours[$i] ?? $c['others'],
                'label' => $row['label'],
                'billing' => Format::compact('billing', $row['billing']),
                'share' => Format::percent($row['share'], 0),
                'collected' => Format::ratio($row['collection_ratio'], 0).' collected',
            ];
            $slices[] = ['value' => (float) Money::cell($row['billing']), 'color' => $groupColours[$i] ?? $c['others'], 'text' => Format::percent($row['share'], 0)];
        }

        $ages = null;

        if (isset($d['arrears_ages'])) {
            $max = max(1.0, ...array_map(fn ($row) => (float) Money::cell($row['owed']), $d['arrears_ages']['rows']));
            $ages = [
                'title' => 'Arrears by days since last payment',
                'caption' => $d['arrears_ages']['caption'],
                'svg' => DashboardChartSvg::bars(array_map(fn ($row) => ['label' => $row['label'], 'value' => (float) Money::cell($row['owed']), 'text' => Format::compact('billing', $row['owed'])], $d['arrears_ages']['rows']), $max, $c['bars']),
            ];
        }

        $efficiency = null;

        if (isset($d['district_efficiency'])) {
            $eff = $d['district_efficiency'];
            $efficiency = [
                'title' => 'Collection efficiency by district',
                'caption' => 'Every district of the region, '.$d['period_label'].'. Actual / target for the period; the line is 100%.',
                'svg' => DashboardChartSvg::bars(array_map(fn ($row) => ['label' => $row['name'], 'value' => $row['efficiency'], 'text' => Format::percent($row['efficiency']), 'bold' => $row['is_selected']], $eff['rows']), (float) $eff['axis_max'], $c['efficiency'], 100.0),
            ];
        }

        $heat = $d['heat'];
        $heatRows = [];

        foreach (array_merge($heat['rows'], [$heat['total'] + ['is_total' => true]]) as $row) {
            $heatRows[] = [
                'name' => $row['name'],
                'bold' => $row['is_total'] ?? false,
                'cells' => array_map(fn ($cell) => $cell['uploaded']
                    ? ['text' => Format::ratio($cell['ratio'], 0), 'fill' => $cell['band'] ? CommercialKpiService::RATIO_BANDS[$cell['band']]['pdf'] : '#f3f4f6']
                    : ['text' => '', 'fill' => '#ffffff'], $row['cells']),
            ];
        }

        $summary = $d['summary'];
        $summaryRows = [];

        foreach (array_merge($summary['rows'], [$summary['total'] + ['is_total' => true]]) as $row) {
            $summaryRows[] = [
                'bold' => $row['is_total'] ?? false,
                'cells' => [
                    $row['name'],
                    Format::count($row['customers']),
                    Format::cell('sales', $row['sales']),
                    Format::cell('billing', $row['billing']),
                    Format::cell('collection', $row['collection']),
                    $summary['has_efficiency'] ? Format::percent($row['efficiency']) : Format::ratio($row['collection_ratio']),
                    Format::cell('billing', $row['arrears']),
                ],
            ];
        }

        $ranking = null;

        if ($d['ranking']) {
            $ranking = [
                'title' => 'Where districts stand',
                'caption' => 'Collection efficiency for '.$d['period_label'].', highest first ('.RankingService::GROUPS[$d['ranking']['group']].').',
                'sentence' => $d['ranking']['sentence'],
                'rows' => array_map(fn ($row) => [
                    'rank' => $row['rank'] === null ? '-' : (string) $row['rank'],
                    'name' => $row['name'],
                    'actual' => Format::compact('collection', $row['actual']),
                    'efficiency' => $row['efficiency'] === null ? 'No target' : Format::percent($row['efficiency']),
                    'bold' => $row['is_you'],
                ], $d['ranking']['rows']),
            ];
        }

        return [
            'title' => 'Commercial dashboard',
            'meta' => [
                'Region' => $d['region_name'],
                'District' => $d['place'] ?? 'All districts',
                'Period' => $d['period_label'],
                'Customers' => $d['segment_label'],
                'Generated' => $generatedAt->format('j F Y, H:i'),
            ],
            'notices' => array_values(array_filter([
                $d['capped_text'],
                $d['skipped_text'],
                $d['collection_partial'] ? 'Collection for some months of this period excludes prior-month and offset payments (they were read before those payments were kept).' : null,
                $d['has_targets'] && ! $d['targets_set'] ? 'Targets for this period have not been set yet, so there is no efficiency.' : null,
                $d['segment'] === Vocabulary::OTHERS ? 'Others has no targets, so no efficiency.' : null,
            ])),
            'cards' => $cards,
            'trend' => [
                'title' => 'Billing and collection by month',
                'caption' => $place.', GH¢. The 12 months up to '.$d['to_label'].($chart['has_targets'] ? ', with each month\'s target (dashed)' : '').'; a month not uploaded is a gap.',
                'svg' => DashboardChartSvg::line(array_map(fn ($key) => Period::fromKey($key)->format('M'), $chart['months']), $series),
                'legend' => array_map(fn ($s) => ['label' => $s['label'], 'colour' => $s['color'], 'dashed' => ! empty($s['dashed'])], $series),
                'table' => $trendTable,
            ],
            'groups' => [
                'title' => 'Billing by customer group',
                'caption' => $place.', '.$d['period_label'].', GH¢',
                'svg' => DashboardChartSvg::doughnut($slices, Format::compact('billing', $d['groups']['billing']), 'GH¢ billed'),
                'rows' => $groups,
            ],
            'ages' => $ages,
            'efficiency' => $efficiency,
            'heat' => [
                'title' => 'Collection ratio by month',
                'caption' => 'Collection / billing, the '.count($heat['months']).' months up to '.$d['to_label'].($heat['by'] === 'routes' ? ', by route' : ', by district').'. An empty cell is a month not uploaded.',
                'headings' => array_merge([$heat['by'] === 'routes' ? 'Route' : 'District'], $heat['labels']),
                'rows' => $heatRows,
                'legend' => array_map(fn ($band) => ['label' => $band['label'], 'fill' => $band['pdf']], array_values(CommercialKpiService::RATIO_BANDS)),
            ],
            'summary' => [
                'title' => $summary['by'] === 'routes' ? 'Route summary' : 'District summary',
                'caption' => $d['period_label'].'. '.($summary['has_efficiency'] ? 'Efficiency counts '.($d['segment'] === Vocabulary::ALL ? 'Private and Government only' : $d['segment_label']).'. ' : 'Routes have no targets: the ratio is collection / billing. ').'Customers and arrears are as at the end of '.$d['to_label'].'.',
                'headings' => [$summary['by'] === 'routes' ? 'Route' : 'District', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', $summary['has_efficiency'] ? 'Collection efficiency' : 'Collection ratio', 'Arrears (GH¢)'],
                'rows' => $summaryRows,
            ],
            'ranking' => $ranking,
            'notes' => $d['notes'],
            // For the audit row: counts only.
            'counts' => [
                'cards' => count($cards),
                'summary_rows' => count($summary['rows']),
                'heat_rows' => count($heat['rows']),
                'ranking_rows' => $ranking ? count($ranking['rows']) : 0,
            ],
            'file' => ['region' => (string) ($d['place'] ?? $d['region_name']), 'period' => $d['from'].'_'.$d['to']],
        ];
    }

    /** A card icon (public/images/commercial) as a data URI, so Dompdf needs no remote or file access. */
    protected function iconUri(string $file): ?string
    {
        $path = public_path('images/commercial/'.basename($file));

        return is_file($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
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
