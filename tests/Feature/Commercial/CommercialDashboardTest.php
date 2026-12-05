<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Overview;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CommercialBooksVersion;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\FactReader;
use App\Services\Commercial\InsightService;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\TargetService;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * The Overview's Dashboard tab (DashboardService): a report period of uploaded months. Every figure below is worked by hand
 * from the workbook defaults: a customer bills GH¢ 108 (100 water + 2 + 1 + 5), pays GH¢ 100 and owes GH¢ 58 (50 + 108 - 100).
 *
 * Amasaman, Private, in the three-month fixture (May, June, July 2026):
 *   May  2 customers: sales 20 m3, billing 216, collection 100 (one pays nothing), owed 58 + 158 = 216
 *   June 3 customers: sales 30, billing 324, collection 200, owed 274
 *   July 4 customers: sales 40, billing 432, collection 300, owed 332
 * Monthly Private targets of Amasaman for 2026: sales 25 m3, billing GH¢ 300, collection GH¢ 250.
 */
class CommercialDashboardTest extends CommercialTestCase
{
    private function dashboard(): DashboardService
    {
        return app(DashboardService::class);
    }

    /** A month of Accra West: sampleMonth() plus $extra Private customers on Amasaman 4602. */
    private function month(string $period, int $extra = 0): BillingWorkbook
    {
        $book = $this->sampleMonth($period);

        if ($extra > 0) {
            $book->route('AMASAMAN', '4602', array_map(fn ($i) => BillingWorkbook::customer('10000000009'.$i), range(1, $extra)));
        }

        return $book;
    }

    private function threeMonths(): User
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('May-2026 - May-2026'));
        $this->publishMonth($this->month('June-2026 - June-2026', 1));
        $this->publishMonth($this->month('July-2026 - July-2026', 2));
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['sales' => '25', 'billing' => '300', 'collection' => '250']]]);

        return $rcom;
    }

    /** The payload for a viewer, a period and a group (the district, when given, as a model already inside the reach). */
    private function build(User $user, ?string $from, ?string $to, string $segment = 'private', ?int $districtId = null, ?int $region = null): ?array
    {
        $months = app(CommercialKpiService::class)->context($user, $region)['months'];
        $period = $this->dashboard()->period($months, $from, $to);

        return $this->dashboard()->build($user, $period, $segment, $region, $districtId ? $this->scope()->findDistrict($user, $districtId) : null);
    }

    private function card(array $payload, string $key): ?array
    {
        return collect($payload['cards'])->firstWhere('key', $key);
    }

    // ------------------------------------------------------------------ the period's figures

    public function test_flows_are_summed_and_customers_and_arrears_are_the_to_month(): void
    {
        $rcom = $this->threeMonths();
        $d = $this->build($rcom, '2026-05', '2026-07', 'private', $this->amasaman->id);

        $this->assertSame(['2026-05', '2026-06', '2026-07'], $d['months']);
        $this->assertSame('90.000', $this->card($d, 'sales')['value'], '20 + 30 + 40 m3');
        $this->assertSame(97200, $this->card($d, 'billing')['value'], 'GH¢ 216 + 324 + 432');
        $this->assertSame(60000, $this->card($d, 'collection')['value'], 'GH¢ 100 + 200 + 300');
        $this->assertSame(4, $this->card($d, 'customers')['value'], 'July\'s customers, not 2 + 3 + 4');
        $this->assertSame(33200, $this->card($d, 'arrears')['value'], 'July\'s owed (58 + 158 + 58 + 58), not a sum of months');

        // Target for the period = monthly x 3 uploaded months; efficiency on the summed actual.
        $this->assertSame(120.0, $this->card($d, 'sales_efficiency')['value'], '90 / (25 x 3)');
        $this->assertSame(108.0, $this->card($d, 'billing_efficiency')['value'], '972 / (300 x 3)');
        $this->assertSame(80.0, $this->card($d, 'collection_efficiency')['value'], '600 / (250 x 3)');
        $this->assertStringContainsString('972 of 900 target', $this->card($d, 'billing_efficiency')['text']);
    }

    public function test_a_month_not_uploaded_is_skipped_and_not_counted_in_the_target(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('May-2026 - May-2026'));
        $this->publishMonth($this->month('July-2026 - July-2026', 2));
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '300']]]);

        $d = $this->build($rcom, '2026-05', '2026-07', 'private', $this->amasaman->id);

        $this->assertSame(['2026-05', '2026-07'], $d['months']);
        $this->assertSame(1, $d['skipped']);
        $this->assertStringContainsString('1 month in this period has not been uploaded', $d['skipped_text']);
        $this->assertSame(21600 + 43200, $this->card($d, 'billing')['value']);
        // Target = GH¢ 300 x 2 uploaded months (June does not count against the district): 648 / 600.
        $this->assertSame(108.0, $this->card($d, 'billing_efficiency')['value']);
    }

    public function test_all_is_private_plus_government_and_a_year_without_a_target_has_none(): void
    {
        $rcom = $this->threeMonths();

        // An old ?segment=others link is Private; the Not counted 651 customer (GH¢ 108 a month) is in no card.
        $old = $this->build($rcom, '2026-05', '2026-07', 'others', $this->amasaman->id);
        $this->assertSame('private', $old['segment']);
        $this->assertSame(['customers', 'sales', 'billing', 'collection', 'arrears', 'sales_efficiency', 'billing_efficiency', 'collection_efficiency'], array_column($old['cards'], 'key'));
        $all = $this->build($rcom, '2026-05', '2026-07', 'all', $this->amasaman->id);
        $this->assertSame(97200, $this->card($all, 'billing')['value'], 'All = Private + Government: 216 + 324 + 432, the 651 fee left out');
        $this->assertSame($this->card($old, 'billing')['value'], $this->card($all, 'billing')['value'], 'Amasaman has no Government customer');
        $this->assertSame(4, $this->card($all, 'customers')['value'], 'July\'s counted customers: the 651 fee is not one');

        $government = $this->build($rcom, '2026-05', '2026-07', 'mda', $this->amasaman->id);
        $this->assertNull($this->card($government, 'billing_efficiency')['value'], 'no Government target: blank, never 0');

        // A period across the year end: December 2025 has no target, so the whole period has none.
        $this->publishMonth($this->month('December-2025 - December-2025'));
        $across = $this->build($rcom, '2025-12', '2026-07', 'private', $this->amasaman->id);
        $this->assertSame(4, count($across['months']));
        $this->assertNull($this->card($across, 'billing_efficiency')['value']);
    }

    public function test_previous_period_and_no_earlier_period(): void
    {
        $rcom = $this->threeMonths();

        $july = $this->build($rcom, '2026-07', '2026-07', 'private', $this->amasaman->id);
        $this->assertSame(33.3, $this->card($july, 'billing')['change'], '432 against June\'s 324');
        $this->assertSame(36.0, $this->card($july, 'billing_efficiency')['change'], '144.0% against 108.0%, in points');
        $this->assertSame('pts', $this->card($july, 'billing_efficiency')['change_unit']);
        $this->assertSame(33.3, $this->card($july, 'customers')['change'], '4 customers against 3');
        $this->assertSame(21.2, $this->card($july, 'arrears')['change'], '332 against 274');
        $this->assertFalse($this->card($july, 'arrears')['up_is_good']);

        // Two months, June..July: only one uploaded month before, so no earlier period of the same length.
        $two = $this->build($rcom, '2026-06', '2026-07', 'private', $this->amasaman->id);
        $this->assertNull($this->card($two, 'billing')['change']);
        $this->assertSame('No earlier period to compare with', $this->card($two, 'billing')['text']);
        $this->assertSame(100.0, $this->card($two, 'customers')['change'], 'snapshots compare with the last uploaded month before From: 4 in July against 2 in May');
    }

    public function test_the_period_is_validated_swapped_defaulted_and_capped(): void
    {
        $months = ['2026-07', '2026-06', '2026-05', '2024-01'];
        $d = $this->dashboard();

        $default = $d->period($months, null, null);
        $this->assertSame(['2026-07', '2026-07'], [$default['from'], $default['to']], 'the latest month only');
        $this->assertFalse($default['fell_back']);

        $swapped = $d->period($months, '2026-07', '2026-05');
        $this->assertSame(['2026-05', '2026-07'], [$swapped['from'], $swapped['to']]);
        $this->assertTrue($swapped['swapped']);

        foreach ([['2026-04', '2026-07'], ['2026-13', '2026-07'], ['bad', 'x'], ['2026-05', '2027-01']] as [$from, $to]) {
            $fallback = $d->period($months, $from, $to);
            $this->assertSame(['2026-07', '2026-07'], [$fallback['from'], $fallback['to']], "$from..$to is not an uploaded pair");
            $this->assertTrue($fallback['fell_back']);
        }

        $capped = $d->period($months, '2024-01', '2026-07');
        $this->assertTrue($capped['capped']);
        $this->assertSame('2026-05', $capped['from'], 'cut to 24 calendar months ending at To: the first uploaded month inside');

        config(['gwl.commercial_dashboard_max_months' => 2]);
        $this->assertSame('2026-06', $d->period($months, '2026-05', '2026-07')['from']);
    }

    public function test_a_month_of_another_region_falls_back_to_the_default(): void
    {
        $this->threeMonths();
        $ashanti = $this->officer('CO900', $this->ashantiOffice);

        // Accra West's months are not in Ashanti's list.
        $this->assertSame([], app(CommercialKpiService::class)->context($ashanti)['months']);
        $this->assertNull($this->build($ashanti, '2026-05', '2026-07'));
    }

    public function test_year_to_date_figures_are_unchanged(): void
    {
        $rcom = $this->threeMonths();
        $july = app(CommercialKpiService::class)->overview($rcom, '2026-07', 'private');
        $amasaman = collect($july['districts'])->firstWhere('district_id', $this->amasaman->id)['kpis']['billing'];

        $this->assertSame(90000, $amasaman['ytd_target'], 'GH¢ 300 x 3 uploaded months');
        $this->assertSame(108.0, $amasaman['ytd_efficiency']);
        $this->assertSame(144.0, $amasaman['efficiency']);
        $this->assertSame(27.0, $amasaman['year_share'], '972 / 3,600');
    }

    // ------------------------------------------------------------------ charts and tables

    public function test_the_monthly_chart_has_gaps_and_the_groups_add_up_to_all(): void
    {
        $rcom = $this->threeMonths();
        $d = $this->build($rcom, '2026-05', '2026-07');
        $chart = $d['chart'];

        $this->assertCount(12, $chart['months']);
        $this->assertSame('2025-08', $chart['months'][0]);
        $this->assertSame('2026-07', $chart['months'][11]);
        $this->assertNull($chart['billing_pesewas'][0], 'August 2025 was never uploaded: a gap, not 0');
        $this->assertSame('Not uploaded', $chart['notes'][0]);
        // May, Private, region: Amasaman 216 + Sowutuom 208 + Odorkor 108.
        $this->assertSame(53200, $chart['billing_pesewas'][9]);
        $this->assertNull($chart['billing_target_pesewas'][11], 'Sowutuom and Odorkor have figures but no target: no region target');
        $this->assertSame(30000, $this->build($rcom, '2026-05', '2026-07', 'private', $this->amasaman->id)['chart']['billing_target_pesewas'][11], 'the monthly target of Amasaman');

        $all = $this->build($rcom, '2026-05', '2026-07', 'all');
        $groups = $all['groups'];
        $this->assertSame(['private', 'mda'], array_column($groups['rows'], 'segment'), 'the doughnut has two groups');
        $this->assertSame($this->card($all, 'billing')['value'], array_sum(array_column($groups['rows'], 'billing')), 'Private + Government add up to All');
        $this->assertSame($groups['billing'], $this->card($all, 'billing')['value']);
    }

    public function test_heat_table_rows_are_districts_or_own_routes_keyed_by_district_and_code(): void
    {
        $rcom = $this->threeMonths();

        $region = $this->build($rcom, '2026-05', '2026-07')['heat'];
        $this->assertSame('districts', $region['by']);
        $this->assertSame(['2026-03', '2026-04', '2026-05', '2026-06', '2026-07'], $region['months']);
        $amasaman = collect($region['rows'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertFalse($amasaman['cells'][0]['uploaded'], 'March was not uploaded: an empty cell');
        $this->assertNull($amasaman['cells'][0]['ratio']);
        $this->assertEqualsWithDelta(300 / 432, $amasaman['cells'][4]['ratio'], 0.0001);
        $this->assertSame('low', $amasaman['cells'][4]['band'], '69% is under 80%');

        $district = $this->officer('CO002', $this->amasaman);
        $routes = $this->build($district, '2026-05', '2026-07')['heat'];
        $this->assertSame('routes', $routes['by']);
        $this->assertSame([$this->amasaman->id.'-4601', $this->amasaman->id.'-4602'], array_column($routes['rows'], 'key'));
        $this->assertSame('Amasaman District 4601', $routes['rows'][0]['name']);
        $this->assertEqualsWithDelta(100 / 216, $routes['rows'][0]['cells'][4]['ratio'], 0.0001, 'Amasaman 4601 only, never Sowutuom 4601');

        // A region reader who picks Sowutuom sees Sowutuom 4601 (the same code, another route).
        $sowutuom = $this->build($rcom, '2026-05', '2026-07', 'private', $this->sowutuom->id)['heat'];
        $this->assertSame([$this->sowutuom->id.'-4601'], array_column($sowutuom['rows'], 'key'));
        $this->assertEqualsWithDelta(100 / 208, $sowutuom['rows'][0]['cells'][4]['ratio'], 0.0001);
    }

    public function test_bands_are_defined_once(): void
    {
        $kpi = app(CommercialKpiService::class);

        $this->assertSame('high', $kpi->ratioBand(0.90));
        $this->assertSame('good', $kpi->ratioBand(0.8999));
        $this->assertSame('good', $kpi->ratioBand(0.85));
        $this->assertSame('fair', $kpi->ratioBand(0.80));
        $this->assertSame('low', $kpi->ratioBand(0.7999));
        $this->assertNull($kpi->ratioBand(null));
    }

    public function test_the_summary_table_is_districts_for_a_region_reader_and_routes_for_a_district_user(): void
    {
        $rcom = $this->threeMonths();

        $summary = $this->build($rcom, '2026-05', '2026-07')['summary'];
        $this->assertSame('districts', $summary['by']);
        $row = collect($summary['rows'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame([4, '90.000', 97200, 60000, 80.0, 33200], [$row['customers'], $row['sales'], $row['billing'], $row['collection'], $row['efficiency'], $row['arrears']]);
        $this->assertSame('Region total', $summary['total']['name']);
        $this->assertSame(97200 + 3 * 20800 + 3 * 10800, $summary['total']['billing']);

        $routes = $this->build($this->officer('CO002', $this->amasaman), '2026-05', '2026-07')['summary'];
        $this->assertSame('routes', $routes['by']);
        $this->assertSame(['4601', '4602'], array_column($routes['rows'], 'route_code'));
        $this->assertSame(64800, $routes['rows'][0]['billing'], 'Amasaman 4601: GH¢ 216 x 3');
        $this->assertSame(2, $routes['rows'][1]['customers'], '4602 in July');
        $this->assertFalse($routes['has_efficiency'], 'routes have no targets');
    }

    // ------------------------------------------------------------------ reach

    public function test_a_district_user_gets_no_peer_figures_except_the_ranking(): void
    {
        $this->threeMonths();
        $district = $this->officer('CO002', $this->amasaman);
        $d = $this->build($district, '2026-05', '2026-07');

        $this->assertFalse($d['reads_region']);
        $this->assertArrayNotHasKey('district_efficiency', $d);
        $this->assertSame('Amasaman District', $d['place']);
        $this->assertSame([$this->amasaman->id], array_unique(array_column($d['heat']['rows'], 'district_id')));
        $this->assertNotEmpty($d['ranking']['rows']);

        foreach ($d['ranking']['rows'] as $row) {
            $this->assertSame(RankingService::COLUMNS, array_keys($row), 'only the pinned ranking columns');
        }

        $you = collect($d['ranking']['rows'])->firstWhere('is_you', true);
        $this->assertSame('Amasaman District', $you['name']);
        $this->assertSame(80.0, $you['efficiency'], 'the period ranking: 600 / 750');
        $this->assertSame(1, $you['rank']);
        $this->assertSame(60000, $you['actual']);
    }

    public function test_the_period_ranking_keeps_the_month_ranking_for_one_month(): void
    {
        $rcom = $this->threeMonths();
        $rankings = app(RankingService::class);

        $this->assertSame($rankings->rankingPeers($rcom, '2026-07')['kpis'], $rankings->rankingPeers($rcom, '2026-07', null, null, '2026-07')['kpis']);
        $period = $rankings->rankingPeers($rcom, '2026-07', null, null, '2026-05');
        $this->assertSame('2026-05', $period['from']);
        $this->assertSame(80.0, collect($period['kpis']['collection']['rows'])->firstWhere('name', 'Amasaman District')['efficiency']);
    }

    public function test_the_region_reader_gets_efficiency_by_district(): void
    {
        $rcom = $this->threeMonths();
        $d = $this->build($rcom, '2026-05', '2026-07', 'private', $this->amasaman->id);

        $rows = $d['district_efficiency']['rows'];
        $this->assertSame('Amasaman District', $rows[0]['name'], 'the only district with a target ranks first');
        $this->assertSame(80.0, $rows[0]['efficiency']);
        $this->assertTrue($rows[0]['is_selected']);
        $this->assertNull(collect($rows)->firstWhere('district_id', $this->sowutuom->id)['efficiency']);
        $this->assertSame(110, $d['district_efficiency']['axis_max']);
    }

    public function test_the_district_select_answers_404_outside_the_reach(): void
    {
        $this->threeMonths();
        $district = $this->officer('CO002', $this->amasaman);

        // Own district: allowed (and ignored: a district user reads only it).
        Livewire::actingAs($district)->withQueryParams(['tab' => 'dashboard', 'district' => $this->amasaman->id])->test(Overview::class)->assertOk();

        Livewire::actingAs($district)->withQueryParams(['tab' => 'dashboard', 'district' => $this->sowutuom->id])->test(Overview::class)->assertNotFound();
        Livewire::actingAs($district)->withQueryParams(['tab' => 'dashboard', 'district' => 'abc'])->test(Overview::class)->assertNotFound();
    }

    public function test_a_region_reader_cannot_pick_another_regions_district(): void
    {
        $this->threeMonths();

        Livewire::actingAs($this->rcom())->withQueryParams(['tab' => 'dashboard', 'district' => $this->kumasi->id])->test(Overview::class)->assertNotFound();
    }

    public function test_reach_of_each_kind_of_viewer(): void
    {
        $this->threeMonths();

        // Head Office: nothing by default, every region (picked) with the switch.
        $headOffice = $this->holder('HO001', $this->headOffice, ['commercial.view']);
        $this->assertNull($this->build($headOffice, null, null));
        config(['gwl.commercial_head_office_reads_regions' => true]);
        $ho = $this->build($headOffice, null, null, 'private', null, $this->accraWest->id);
        $this->assertTrue($ho['reads_region']);
        $this->assertArrayHasKey('district_efficiency', $ho);
        config(['gwl.commercial_head_office_reads_regions' => false]);

        $super = $this->build($this->superAdmin(), null, null, 'private', null, $this->accraWest->id);
        $this->assertSame('2026-07', $super['to']);
        $this->assertTrue($super['reads_region']);

        $manager = $this->build($this->districtManager('DM001', $this->amasaman), null, null);
        $this->assertFalse($manager['reads_region']);
        $this->assertSame('routes', $manager['summary']['by']);
        $this->assertArrayHasKey('arrears_ages', $manager, 'a district manager holds view_customers');

        $this->assertNull($this->build($this->homeless('NE001', ['commercial_officer']), null, null), 'no employee, no reach');
    }

    public function test_arrears_ages_need_view_customers(): void
    {
        $rcom = $this->threeMonths();
        $viewer = $this->holder('VW001', $this->regionalOffice, ['commercial.view']);

        $this->assertArrayNotHasKey('arrears_ages', $this->build($viewer, null, null));

        $ages = $this->build($rcom, '2026-07', '2026-07', 'private', $this->amasaman->id)['arrears_ages'];
        $bands = array_column($ages['rows'], 'owed', 'band');
        // July, Amasaman, Private: three customers paid on 15 July (58 each), one last paid on 1 March (158, 152 days).
        $this->assertSame(3 * 5800, $bands['within_30']);
        $this->assertSame(15800, $bands['91_180']);
        $this->assertSame(33200, $ages['owed']);
    }

    // ------------------------------------------------------------------ the tab, the cache, the flag

    public function test_the_default_tab_is_the_overview_and_each_tab_runs_only_its_own_queries(): void
    {
        $rcom = $this->threeMonths();

        $this->mock(DashboardService::class, fn ($mock) => $mock->shouldNotReceive('build')->shouldNotReceive('period'));
        Livewire::actingAs($rcom)->test(Overview::class)->assertViewHas('tab', 'overview')->assertSee('Districts at a glance');
        Livewire::actingAs($rcom)->withQueryParams(['tab' => 'nonsense'])->test(Overview::class)->assertViewHas('tab', 'overview');
        $this->forgetMock(DashboardService::class);

        $kpi = Mockery::mock(CommercialKpiService::class.'[overview]', [app(CommercialScope::class), app(FactReader::class), app(TargetService::class)]);
        $kpi->shouldNotReceive('overview');
        $this->app->instance(CommercialKpiService::class, $kpi);
        $this->mock(InsightService::class, fn ($mock) => $mock->shouldNotReceive('thingsToLookAt'));

        $component = Livewire::actingAs($rcom)->withQueryParams(['tab' => 'dashboard'])->test(Overview::class)
            ->assertViewHas('tab', 'dashboard')
            ->assertSee('Billing and collection by month')
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('Districts at a glance');

        $this->assertSame('2026-07', $component->get('from'), 'the latest month only by default');
        $this->assertSame('2026-07', $component->get('to'));
        $this->assertSame('2026-07', $component->viewData('dashboard')['to']);
    }

    public function test_the_screen_shows_the_services_payload_and_the_period_is_separate_from_the_month(): void
    {
        $rcom = $this->threeMonths();

        $component = Livewire::actingAs($rcom)->withQueryParams(['tab' => 'dashboard', 'from' => '2026-05', 'to' => '2026-07', 'month' => '2026-06'])->test(Overview::class);
        $this->assertSame($this->build($rcom, '2026-05', '2026-07'), $component->viewData('dashboard'));
        $this->assertSame('2026-06', $component->get('month'), 'the Overview\'s month is left alone');

        $component->set('to', '2026-06');
        $this->assertSame(['2026-05', '2026-06'], $component->viewData('dashboard')['months']);
    }

    public function test_the_cache_key_follows_the_books_version(): void
    {
        $rcom = $this->threeMonths();
        $before = $this->dashboard()->cacheKey($rcom, $this->accraWest->id, null, '2026-05', '2026-07', 'private');

        CommercialBooksVersion::touch($this->accraWest->id);

        $this->assertNotSame($before, $this->dashboard()->cacheKey($rcom, $this->accraWest->id, null, '2026-05', '2026-07', 'private'));
        $this->assertNotSame(
            $this->dashboard()->cacheKey($rcom, $this->accraWest->id, null, '2026-05', '2026-07', 'private'),
            $this->dashboard()->cacheKey($rcom, $this->accraWest->id, $this->amasaman->id, '2026-05', '2026-07', 'private'),
        );
    }

    // ------------------------------------------------------------------ the PDF

    public function test_the_pdf(): void
    {
        $rcom = $this->threeMonths();
        $params = ['report' => 'dashboard', 'format' => 'pdf', 'from' => '2026-05', 'to' => '2026-07', 'segment' => 'private'];

        $response = $this->actingAs($rcom)->get(route('commercial.export', $params));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'dashboard', 'format' => 'xlsx'] + $params))->assertNotFound();
        $this->actingAs($rcom)->get(route('commercial.export', ['district' => $this->kumasi->id] + $params))->assertNotFound();
        $this->actingAs($this->officer('CO002', $this->amasaman))->get(route('commercial.export', ['district' => $this->sowutuom->id] + $params))->assertNotFound();
        $this->actingAs($this->districtManager('DM001', $this->amasaman))->get(route('commercial.export', $params))->assertForbidden();

        $rows = AuditLog::query()->where('action', 'commercial.export_dashboard_pdf')->get();
        $this->assertCount(1, $rows, 'one row per download, none for a refused one');
        $json = json_encode($rows->first()->toArray());
        $this->assertStringContainsString('"from":"2026-05"', $json);
        $this->assertStringContainsString('"rows":4', $json);
        $this->assertStringNotContainsString('Amasaman', $json);
        $this->assertStringNotContainsString('97200', $json);
        $this->assertStringNotContainsString('972', $json);
    }

    public function test_the_pdf_layout_is_built_from_the_screens_payload(): void
    {
        $rcom = $this->threeMonths();
        $exports = app(CommercialExportService::class);

        $private = $this->build($rcom, '2026-05', '2026-07', 'private', $this->amasaman->id);
        $layout = $exports->dashboard($private, now());
        $this->assertSame('972', collect($layout['cards'])->firstWhere('label', 'Billing (GH¢)')['value']);
        $this->assertSame('80.0%', collect($layout['cards'])->firstWhere('label', 'Collection efficiency')['value']);
        $html = view('exports.commercial-dashboard-pdf', ['report' => $layout])->render();
        $this->assertStringContainsString('Collection ratio by month', $html);
        $this->assertStringContainsString(CommercialKpiService::RATIO_BANDS['low']['pdf'], $html);

        // The values are printed on the bars of the PDF from the same strings as the screen (value_label).
        $region = $this->build($rcom, '2026-05', '2026-07', 'private');
        $pdf = $exports->dashboard($region, now());

        $svg = fn (string $uri) => base64_decode(substr($uri, strpos($uri, ',') + 1));

        foreach (array_column($region['arrears_ages']['rows'], 'value_label') as $text) {
            $this->assertStringContainsString(htmlspecialchars($text, ENT_XML1), $svg($pdf['ages']['svg']), 'the PDF prints the value on every arrears bar');
        }

        foreach (array_column($region['district_efficiency']['rows'], 'value_label') as $text) {
            $this->assertStringContainsString($text, $svg($pdf['efficiency']['svg']), 'and on every efficiency bar');
        }

        $district = $exports->dashboard($this->build($this->officer('CO002', $this->amasaman), '2026-05', '2026-07'), now());
        $this->assertNull($district['efficiency'], 'no efficiency by district for a district user');
        $this->assertSame('Route summary', $district['summary']['title']);
    }

    public function test_the_bars_carry_their_value_label_and_the_chart_renders_it(): void
    {
        $rcom = $this->threeMonths();
        $d = $this->build($rcom, '2026-05', '2026-07');

        // One ready-made text per bar, formatted on the server.
        $ages = $d['arrears_ages']['rows'];
        $this->assertCount(count(ArrearsAgeService::BANDS), $ages);

        foreach ($ages as $row) {
            $this->assertSame(DashboardService::owedLabel($row['owed']), $row['value_label']);
            $this->assertStringStartsWith('GH¢ ', $row['value_label']);
        }

        $efficiency = collect($d['district_efficiency']['rows'])->keyBy('district_id');
        $this->assertSame('80.0%', $efficiency[$this->amasaman->id]['value_label'], 'GH¢ 600 collected of a GH¢ 750 target: the formatted efficiency');
        $this->assertSame('No target', $efficiency[$this->sowutuom->id]['value_label'], 'no target: no bar, the text says so');

        // The chart component hands the strings to the browser (bar and hbar only) and marks itself.
        $html = Blade::render('<x-ui.chart type="hbar" label="Test" :labels="[\'A\', \'B\']" :series="[[\'label\' => \'X\', \'data\' => [1, 2]]]" :value-labels="[\'GH¢ 1\', \'50.0%\']" />');
        $this->assertStringContainsString('has-value-labels', $html);
        $this->assertStringContainsString('valueLabels', $html);
        $this->assertStringContainsString('50.0%', $html);
        $line = Blade::render('<x-ui.chart type="line" label="Test" :labels="[\'A\']" :series="[[\'label\' => \'X\', \'data\' => [1]]]" :value-labels="[\'ignored\']" />');
        $this->assertStringNotContainsString('has-value-labels', $line, 'a line chart never draws value labels');
        $this->assertStringNotContainsString('ignored', $line);

        Livewire::actingAs($rcom)->withQueryParams(['tab' => 'dashboard', 'from' => '2026-05', 'to' => '2026-07'])->test(Overview::class)
            ->assertSeeHtml('has-value-labels');
    }

    public function test_with_the_flag_off_the_dashboard_is_gone(): void
    {
        $rcom = $this->rcom();
        config(['gwl.commercial_module_enabled' => false]);

        $this->withoutExceptionHandling();
        $this->expectException(NotFoundHttpException::class);
        Livewire::actingAs($rcom)->withQueryParams(['tab' => 'dashboard'])->test(Overview::class);
    }
}
