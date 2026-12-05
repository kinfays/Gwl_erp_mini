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
                    'headings' => ['Route', 'Code', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', 'Collection ratio %', 'Share of billing %', Vocabulary::TOTAL_ARREARS.' (GH¢)'],
                    'rows' => $routeRows,
                ],
            ], $payload['breakdown'] ? [$this->breakdownTable($payload['breakdown'])] : []),
            'file' => ['region' => $district->district_name, 'period' => $month],
        ];
    }

    /**
     * The category breakdown on its own (the Districts page's "By category" block): the region, or one district inside the
     * reach. Private and Government (MDAs) blocks and their total; a Not counted category never appears.
     */
    public function breakdown(User $user, string $month, int|string|null $region, ?District $district): array
    {
        $breakdown = $this->kpi->breakdown($user, $month, $region, $district?->id);
        abort_unless($breakdown !== null, 404);
        $context = $this->kpi->context($user, $region);

        return [
            'title' => 'Customers, sales, billing and collection by category',
            'meta' => ['Region' => (string) $context['region_name'], 'District' => $district?->district_name ?? 'All districts', 'Month' => Period::label(Period::fromKey($month))],
            'row_count' => array_sum(array_map(fn ($block) => count($block['rows']), $breakdown['blocks'])),
            'notes' => [
                'Private and Government (MDAs) only: a category that is not counted is left out.',
                'Collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment); the collection ratio is collection / billing, "-" when nothing was billed.',
                Vocabulary::TOTAL_ARREARS.' adds up balances above zero only (credits are not netted off, so it can be higher than the closing balance); the closing balance is the net Balance Due of the file (credits included).',
            ],
            'tables' => [$this->breakdownTable($breakdown)],
            'file' => ['region' => $district?->district_name ?? (string) $context['region_name'], 'period' => $month],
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
                'Districts are ranked on '.$groupLabel.' efficiency: the actual against the month\'s target (one monthly value for every month of the year).'.($ranking['group'] === Vocabulary::ALL ? ' Total = Private + Government.' : ''),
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
            $estimated ? ['Billed on an estimate %'] : [],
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
                'Supplied is the Supply Input Volume recorded in Distribution (Final - Initial). Billed is the sales (m3) of ALL customers (Private + Government (MDAs)).',
                'NRW = supplied - billed; NRW % = NRW / supplied. "-" means no figure (not zero). A negative NRW is shown as it is: check meters or timing.',
                'The region total adds the OK districts only. Months that are not OK are gaps in the trend. There is no NRW target.',
            ], $estimated ? ['Billed on an estimate % is the share of customers whose bill was either estimate (as on Trends): a high share means the billed side is itself uncertain.'] : [],
                $money ? ['Value of water lost = NRW (m3) x the average billed rate (billing for the period / billed m3, all customers), only when NRW and billed are above zero.'] : []),
            'tables' => [
                ['title' => 'Districts', 'headings' => $headings, 'rows' => $rows],
                ['title' => 'Trend (12 months)', 'headings' => ['District', 'Month', 'NRW %', 'NRW (m3)', '3-month rolling NRW %', 'Why there is no figure'], 'rows' => $trend],
            ],
            'file' => ['region' => (string) $report['region_name'], 'period' => (string) $report['month']],
        ];
    }

    /** Literal colours of the Breakdown PDF (Dompdf has no CSS variables): bars, then one per bill-status slice. */
    public const BALANCES_PDF_COLOURS = ['arrears' => '#b91c1c', 'accounts' => '#1f5fa8', 'slices' => ['#1f5fa8', '#d9770b', '#0f766e', '#7c3aed', '#6b7280']];

    /**
     * The headings of the Breakdown tab's four tables (BreakdownService::build()), shared by the Excel and the PDF so both say
     * the same thing.
     *
     * @return array<string, list<string>>
     */
    public static function balancesHeadings(): array
    {
        $money = ['Billing (GH¢)', 'Collection (GH¢)', 'Collection ratio %', Vocabulary::TOTAL_ARREARS.' (GH¢)', 'Closing balance (GH¢)'];

        return [
            'statuses' => array_merge(['Account status', 'Disconnected', 'Accounts'], $money),
            'bills' => array_merge(['Bill status', 'Accounts'], $money),
            'bands' => ['Consumption band (m3)', 'Accounts', '% of accounts', 'Water charge (GH¢)', '% of water charge', 'Average charge per account (GH¢)'],
            'routes' => array_merge(['Route', 'Accounts'], $money),
        ];
    }

    /**
     * The Breakdown tab as an Excel workbook (shared TitledReportExport: a Notes sheet, then "Account status", "Bill status",
     * "Consumption bands", "Top 10 routes"). Only lays out the payload: money and counts are number cells, a missing figure is
     * "-", labels stay text. No account name or number is in the payload, so none is in the file.
     */
    public function balances(array $b): array
    {
        $h = self::balancesHeadings();
        $ratio = fn (?float $ratio) => $ratio === null ? '-' : round($ratio * 100, 1);
        $line = fn (array $row) => [$row['accounts'], Money::cell($row['billing']), Money::cell($row['collection']), $ratio($row['collection_ratio']), Money::cell($row['arrears']), Money::cell($row['closing'])];
        $tables = [];

        if ($b['has_customers']) {
            $rows = [];

            foreach ($b['statuses']['rows'] as $row) {
                $rows[] = array_merge([$row['label'], $row['disconnected'] ? 'Yes' : ''], $line($row));
            }

            $rows[] = array_merge(['Total', ''], $line($b['statuses']['total']));
            $tables[] = ['title' => 'Account status', 'headings' => $h['statuses'], 'rows' => $rows];

            $rows = [];

            foreach ($b['bills']['rows'] as $row) {
                $rows[] = array_merge([$row['label']], $line($row));
            }

            $rows[] = array_merge(['Total'], $line($b['bills']['total']));
            $tables[] = ['title' => 'Bill status', 'headings' => $h['bills'], 'rows' => $rows];

            $rows = [];
            $pct = fn (?float $value) => $value === null ? '-' : $value;

            foreach (array_merge($b['bands']['rows'], [$b['bands']['total'] + ['label' => 'Total']]) as $row) {
                $rows[] = [$row['label'], $row['accounts'], $pct($row['accounts_share']), Money::cell($row['charge']), $pct($row['charge_share']), $row['average'] === null ? '-' : Money::cell($row['average'])];
            }

            $tables[] = ['title' => 'Consumption bands', 'headings' => $h['bands'], 'rows' => $rows];
        }

        $rows = [];

        foreach ($b['routes']['rows'] as $row) {
            $rows[] = array_merge([$row['label']], $line($row));
        }

        if ($b['routes']['rows'] !== []) {
            $rows[] = array_merge(['Top '.count($b['routes']['rows']).' routes'], $line($b['routes']['top_total']));
            $rows[] = array_merge(['All routes ('.$b['routes']['route_count'].')'], $line($b['routes']['all_total']));
            $rows[] = ['Share of the top '.count($b['routes']['rows']).' in '.Vocabulary::TOTAL_ARREARS.' %', '', '', '', '', $b['routes']['top_share'] ?? '-', ''];
        }

        $tables[] = ['title' => 'Top '.BreakdownService::TOP_ROUTES.' routes', 'headings' => $h['routes'], 'rows' => $rows];

        return [
            'title' => 'Commercial breakdown: account status, bill status, consumption and top routes',
            'meta' => $this->balancesMeta($b),
            'row_count' => array_sum(array_map(fn ($table) => count($table['rows']), $tables)),
            'notes' => $this->balancesNotes($b),
            'tables' => $tables,
            'file' => ['region' => (string) $b['place'], 'period' => $b['month']],
        ];
    }

    /**
     * The same Breakdown as an A4 landscape PDF (view `exports.commercial-balances-pdf`): the four tables written out with
     * Format, and the four charts drawn by DashboardChartSvg from the payload, printing the SAME value strings as the screen.
     */
    public function balancesPdf(array $b, \DateTimeInterface $generatedAt): array
    {
        $c = self::BALANCES_PDF_COLOURS;
        $h = self::balancesHeadings();
        $money = fn (?int $pesewas) => Format::cell('billing', $pesewas);
        $line = fn (array $row) => [Format::count($row['accounts']), $money($row['billing']), $money($row['collection']), Format::ratio($row['collection_ratio']), $money($row['arrears']), $money($row['closing'])];
        $sections = [];

        if ($b['has_customers']) {
            $a = $b['statuses'];
            $sections[] = [
                'title' => 'Account status: where the arrears sit',
                'sentence' => $a['sentence'],
                'headings' => $h['statuses'],
                'rows' => array_merge(
                    array_map(fn ($row) => ['bold' => false, 'cells' => array_merge([$row['label'], $row['disconnected'] ? 'disconnected' : ''], $line($row))], $a['rows']),
                    [['bold' => true, 'cells' => array_merge(['Total', ''], $line($a['total']))]],
                ),
                'chart_title' => Vocabulary::TOTAL_ARREARS.' by account status (GH¢)',
                'svg' => DashboardChartSvg::bars($this->barRows($a['chart']), $this->maxOf($a['chart']['values']), $c['arrears']),
                'legend' => [],
            ];

            $bs = $b['bills'];
            $slices = [];
            $legend = [];

            foreach ($bs['chart']['labels'] as $i => $label) {
                $colour = $c['slices'][$i % count($c['slices'])];
                $slices[] = ['value' => (float) $bs['chart']['values'][$i], 'color' => $colour, 'text' => $bs['chart']['texts'][$i]];
                $legend[] = ['label' => $label, 'colour' => $colour, 'text' => $bs['chart']['texts'][$i]];
            }

            $sections[] = [
                'title' => 'Bill status: how the current bills were produced',
                'sentence' => $bs['sentence'],
                'headings' => $h['bills'],
                'rows' => array_merge(
                    array_map(fn ($row) => ['bold' => false, 'cells' => array_merge([$row['label']], $line($row))], $bs['rows']),
                    [['bold' => true, 'cells' => array_merge(['Total'], $line($bs['total']))]],
                ),
                'chart_title' => 'Accounts by bill status',
                'svg' => DashboardChartSvg::doughnut($slices, $bs['chart']['center'], $bs['chart']['center_caption']),
                'legend' => $legend,
            ];

            $bands = $b['bands'];
            $sections[] = [
                'title' => 'Consumption profile: usage bands per account',
                'sentence' => $bands['sentence'].($bands['no_charge_sentence'] ? ' '.$bands['no_charge_sentence'] : ''),
                'headings' => $h['bands'],
                'rows' => array_map(fn ($row) => ['bold' => $row['is_total'] ?? false, 'cells' => [$row['label'], Format::count($row['accounts']), Format::percent($row['accounts_share']), $money($row['charge']), Format::percent($row['charge_share']), $row['average'] === null ? '-' : $money($row['average'])]],
                    array_merge($bands['rows'], [$bands['total'] + ['label' => 'Total', 'is_total' => true]])),
                'chart_title' => 'Accounts by consumption band (m3)',
                'svg' => DashboardChartSvg::columns(array_map(fn ($label, $value, $text) => ['label' => $label, 'value' => (float) $value, 'text' => $text], $bands['chart']['labels'], $bands['chart']['values'], $bands['chart']['value_labels']), $this->maxOf($bands['chart']['values']), $c['accounts']),
                'legend' => [],
            ];
        }

        $r = $b['routes'];
        $routeRows = array_map(fn ($row) => ['bold' => false, 'cells' => array_merge([$row['label']], $line($row))], $r['rows']);

        if ($r['rows'] !== []) {
            $routeRows[] = ['bold' => true, 'cells' => array_merge(['Top '.count($r['rows']).' routes'], $line($r['top_total']))];
            $routeRows[] = ['bold' => true, 'cells' => array_merge(['All routes ('.number_format($r['route_count']).')'], $line($r['all_total']))];
            $routeRows[] = ['bold' => false, 'cells' => ['Share of the top '.count($r['rows']), '', '', '', '', Format::percent($r['top_share']), '']];
        }

        $sections[] = [
            'title' => 'Top '.BreakdownService::TOP_ROUTES.' routes by '.Vocabulary::TOTAL_ARREARS,
            'sentence' => $r['sentence'],
            'headings' => $h['routes'],
            'rows' => $routeRows,
            'chart_title' => 'Top '.BreakdownService::TOP_ROUTES.' routes by '.Vocabulary::TOTAL_ARREARS.' (GH¢)',
            'svg' => $r['rows'] !== [] ? DashboardChartSvg::bars($this->barRows($r['chart']), $this->maxOf($r['chart']['values']), $c['arrears']) : null,
            'legend' => [],
        ];

        return [
            'title' => 'Commercial breakdown',
            'meta' => $this->balancesMeta($b) + ['Generated' => $generatedAt->format('j F Y, H:i')],
            'notices' => array_values(array_filter([
                $b['collection_partial'] ? 'This month\'s collection excludes prior-month and offset payments (it was read before they were kept).' : null,
                $b['has_customers'] ? null : 'The customer rows of this month are not kept, so only the routes can be shown.',
            ])),
            'sections' => $sections,
            'notes' => $this->balancesNotes($b),
            'counts' => array_map(fn ($section) => count($section['rows']), $sections),
            'file' => ['region' => (string) $b['place'], 'period' => $b['month']],
        ];
    }

    protected function balancesMeta(array $b): array
    {
        return ['Region' => (string) $b['region_name'], 'District' => $b['district_id'] ? (string) $b['place'] : 'All districts', 'Month' => $b['month_label'], 'Customers' => $b['segment_label']];
    }

    protected function balancesNotes(array $b): array
    {
        return array_values(array_filter([
            $b['segment'] === Vocabulary::ALL ? 'All is Private + Government (MDAs). A category that is not counted is never included.' : $b['segment_label'].' customers only. A category that is not counted is never included.',
            $b['collection_partial'] ? 'This month\'s collection excludes prior-month and offset payments (it was read before they were kept).' : null,
            'Collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment); the collection ratio is collection / billing, "-" when nothing was billed.',
            Vocabulary::TOTAL_ARREARS.': '.Vocabulary::TOTAL_ARREARS_INFO,
            'Closing balance: '.Vocabulary::CLOSING_BALANCE_INFO,
            'Each Total row adds up the same customers; "Other" holds the accounts whose status is blank or not one of the billing system\'s codes.',
            'A route is the district and its code: the same code in another district is another route.',
            $b['has_customers'] ? $b['statuses']['sentence'] : null,
            $b['has_customers'] ? $b['bills']['sentence'] : null,
            $b['has_customers'] ? $b['bands']['sentence'] : null,
            $b['has_customers'] ? $b['bands']['no_charge_sentence'] : 'The customer rows of this month are not kept, so only the routes can be shown.',
            $b['routes']['sentence'],
            'This file holds no customer name or account number.',
        ]));
    }

    /** @return list<array{label: string, value: float, text: string}> */
    protected function barRows(array $chart): array
    {
        return array_map(fn ($label, $value, $text) => ['label' => $label, 'value' => (float) $value, 'text' => $text], $chart['labels'], $chart['values'], $chart['value_labels']);
    }

    protected function maxOf(array $values): float
    {
        return max(1.0, ...array_map(fn ($value) => (float) $value, $values ?: [0]));
    }

    /** Literal colours of the Dashboard PDF (Dompdf has no CSS variables). */
    public const DASHBOARD_PDF_COLOURS = ['billing' => '#1f5fa8', 'collection' => '#d9770b', 'bars' => '#1f5fa8', 'efficiency' => '#d9770b'];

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

        $groupColours = [$c['billing'], $c['collection']];
        $groups = [];
        $slices = [];

        foreach ($d['groups']['rows'] as $i => $row) {
            $groups[] = [
                'colour' => $groupColours[$i] ?? $c['bars'],
                'label' => $row['label'],
                'billing' => Format::compact('billing', $row['billing']),
                'share' => Format::percent($row['share'], 0),
                'collected' => Format::ratio($row['collection_ratio'], 0).' collected',
            ];
            $slices[] = ['value' => (float) Money::cell($row['billing']), 'color' => $groupColours[$i] ?? $c['bars'], 'text' => Format::percent($row['share'], 0)];
        }

        $ages = null;

        if (isset($d['arrears_ages'])) {
            $max = max(1.0, ...array_map(fn ($row) => (float) Money::cell($row['owed']), $d['arrears_ages']['rows']));
            $ages = [
                'title' => Vocabulary::TOTAL_ARREARS.' by days since last payment',
                'caption' => $d['arrears_ages']['caption'],
                'svg' => DashboardChartSvg::bars(array_map(fn ($row) => ['label' => $row['label'], 'value' => (float) Money::cell($row['owed']), 'text' => $row['value_label']], $d['arrears_ages']['rows']), $max, $c['bars']),
            ];
        }

        $efficiency = null;

        if (isset($d['district_efficiency'])) {
            $eff = $d['district_efficiency'];
            $efficiency = [
                'title' => 'Collection efficiency by district',
                'caption' => 'Every district of the region, '.$d['period_label'].'. Actual / target for the period; the line is 100%.',
                'svg' => DashboardChartSvg::bars(array_map(fn ($row) => ['label' => $row['name'], 'value' => $row['efficiency'], 'text' => $row['value_label'], 'bold' => $row['is_selected']], $eff['rows']), (float) $eff['axis_max'], $c['efficiency'], 100.0),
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
                'caption' => $d['period_label'].'. '.($summary['has_efficiency'] ? 'Efficiency counts '.($d['segment'] === Vocabulary::ALL ? 'Private and Government only' : $d['segment_label']).'. ' : 'Routes have no targets: the ratio is collection / billing. ').'Customers and Total Arrears are as at the end of '.$d['to_label'].'.',
                'headings' => [$summary['by'] === 'routes' ? 'Route' : 'District', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', $summary['has_efficiency'] ? 'Collection efficiency' : 'Collection ratio', Vocabulary::TOTAL_ARREARS.' (GH¢)'],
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
        $list = ArrearsAgeService::normaliseList($list);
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

    /**
     * A list behind the Customer growth numbers (CustomerGrowthService::exportAccounts()): disconnected or reconnected this
     * month, or last month's accounts not in this file. Names and account numbers are in the FILE only, never in the audit row.
     */
    public function growthAccounts(User $user, string $month, string $segment, ?District $district, string $list, string $search): array
    {
        $growth = app(CustomerGrowthService::class);
        $list = array_key_exists($list, CustomerGrowthService::ACCOUNT_LISTS) ? $list : 'disconnected';
        $result = $growth->exportAccounts($user, $month, $segment, $district?->id, $list, $search, (int) config('gwl.commercial_export_max_rows', 20000));
        $names = $this->scope->districts($user)->pluck('district_name', 'districts.id');
        $rows = [];

        foreach ($result['rows'] as $row) {
            $rows[] = [
                $row['account_no'],
                $row['account_name'],
                ($names[$row['district_id']] ?? '').' '.$row['route_code'],
                $row['category_label'],
                $row['status_before'],
                $row['status_now'],
                Money::cell($row['owed']),
                $row['last_pay_date'] ?? 'Never',
            ];
        }

        return [
            'title' => CustomerGrowthService::ACCOUNT_LISTS[$list],
            'meta' => ['District' => $district?->district_name ?? 'Every district in reach', 'Month' => Period::label(Period::fromKey($month)), 'Customers' => Vocabulary::segmentLabel($segment)],
            'row_count' => $result['count'],
            'notes' => [
                'Disconnected means the status DISC or DISN. Disconnected this month = connected in the previous uploaded month and disconnected now; reconnected = the other way round. A new account is only new.',
                'An account of last month that is not in this file is a check on the upload, never a disconnection.',
                'Owed is a balance above zero; a credit is shown as nothing owed (never netted).',
                'This file holds customer names and account numbers: keep it inside GWL.',
            ],
            'tables' => [[
                'title' => CustomerGrowthService::ACCOUNT_LISTS[$list],
                'headings' => ['Account', 'Name', 'Route', 'Category', 'Status last month', 'Status now', 'Owed (GH¢)', 'Last payment'],
                'rows' => $rows,
            ]],
            'file' => ['region' => $district?->district_name ?? 'region', 'period' => $month],
        ];
    }

    /** The category breakdown (CommercialKpiService::breakdown()), laid out like the company report: the Private and MDAs blocks and their total. */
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

        $rows[] = $line('TOTAL (PRIVATE + GOVERNMENT)', '', $breakdown['total']);

        return [
            'title' => 'By category',
            'headings' => ['Category', 'Code', 'Customers', 'Sales (m3)', 'Billing (GH¢)', 'Collection (GH¢)', 'Collection ratio %', Vocabulary::TOTAL_ARREARS.' (GH¢)', 'Closing balance (GH¢)'],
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
     * efficiency of each district and the region total. Total is Private + Government.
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
            'Customers are grouped as in the company\'s Revenue Summary Report By Category: Private and Government (MDAs). All is the two together.',
            match ($segment) {
                Vocabulary::ALL => 'All is Private + Government (MDAs). Its target and efficiency are the Total (Private + Government).',
                default => 'Each district has one monthly target per figure and group for the year: the target of every month. The year\'s target is that value x 12. Efficiency is the actual against the month\'s target.',
            },
            'Total = Private + Government (MDAs), only when both targets exist.',
            'Sales are the water billed (m3, the Consume column); billing is the Month Total; collection is Total Payments (Paid This Month + Prev Month Payment + Offset Payment).',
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
