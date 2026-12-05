<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\CustomerGrowth;
use App\Livewire\Commercial\Debtors;
use App\Livewire\Commercial\Districts;
use App\Livewire\Commercial\Overview;
use App\Models\AuditLog;
use App\Models\ComCustomerMonth;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\CustomerGrowthService;
use App\Services\Commercial\DashboardService;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\TrendService;
use App\Services\Commercial\Vocabulary;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * The module is between Private and Government (MDAs) ONLY (docs/23 section 1): a category mapped to "Not counted", an unmapped
 * one and a blank one are kept in the data and in the file's reconciliation, and left out of every read. All = Private +
 * Government. Also the category breakdown's District filter.
 *
 * Fixture: Amasaman has two Private customers (611) and a Not counted customer (651, Reconnection Fee) who is billed, owes,
 * pays and is disconnected, so that any leak would show in a count, an amount, a list or a chart. Sowutuom has one Government
 * customer (623).
 */
class NotCountedTest extends CommercialTestCase
{
    private const FEE = '100000000077';

    private function kpi(): CommercialKpiService
    {
        return app(CommercialKpiService::class);
    }

    private function month(string $name, bool $withFee = true): BillingWorkbook
    {
        $amasaman = [BillingWorkbook::customer('100000000001'), BillingWorkbook::customer('100000000002')];

        if ($withFee) {
            $amasaman[] = BillingWorkbook::customer(self::FEE, ['service_category' => '651', 'account_name' => 'Fee Payer', 'consume' => 50, 'account_status' => 'DISC', 'previous_balance' => 900, 'paid_this_month' => 0]);
        }

        return BillingWorkbook::make()->period($name.'-2026 - '.$name.'-2026')
            ->route('AMASAMAN', '4601', $amasaman)
            ->route('SOWUTUOM', '4601', [BillingWorkbook::customer('200000000001', ['service_category' => '623'])]);
    }

    public function test_a_not_counted_customer_appears_in_no_figure_list_chart_export_ranking_or_growth(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('June', false));
        $july = $this->publishMonth($this->month('July'));

        // Kept in the data and in the file's own totals.
        $this->assertSame(1, ComCustomerMonth::query()->where('account_no', self::FEE)->count());
        $this->assertSame(4, $july->customer_count, 'the reconciliation reads every row');
        $this->assertSame(3, $july->preview['totals']['counted']['accounts']);

        // Figures: All = Private + Government in every service.
        $views = [];

        foreach (['private', 'mda', 'all'] as $segment) {
            $views[$segment] = $this->kpi()->overview($rcom, '2026-07', $segment)['total']['figures'];
        }

        foreach (['accounts', 'sales', 'billing', 'collection', 'owed', 'closing', 'disconnected', 'estimated', 'unbilled'] as $key) {
            $sum = $key === 'sales' ? bcadd($views['private'][$key], $views['mda'][$key], 3) : $views['private'][$key] + $views['mda'][$key];
            $this->assertSame($sum, $views['all'][$key], 'All = Private + Government: '.$key);
        }

        $this->assertSame(3, $views['all']['accounts']);
        $this->assertSame('30.000', $views['all']['sales'], 'the fee\'s 50 m3 is not sold water');
        $this->assertSame(0, $views['all']['disconnected'], 'the disconnected fee customer is not counted');

        // The breakdown, the trends, the dashboard, the rankings.
        $codes = array_merge(...array_map(fn ($block) => array_column($block['rows'], 'code'), $this->kpi()->breakdown($rcom, '2026-07')['blocks']));
        $this->assertNotContains('651', $codes);
        $this->assertNotContains('651', array_column(app(TrendService::class)->trends($rcom, '2026-07', 'all')['categories'], 'category'));
        $dashboard = app(DashboardService::class)->build($rcom, app(DashboardService::class)->period(['2026-07', '2026-06'], '2026-06', '2026-07'), 'all');
        $this->assertSame(['private', 'mda'], array_column($dashboard['groups']['rows'], 'segment'));
        $this->assertSame($views['all']['billing'] + $this->kpi()->overview($rcom, '2026-06', 'all')['total']['figures']['billing'], $dashboard['groups']['billing']);
        $this->assertSame(3, array_sum(array_column($dashboard['arrears_ages']['rows'], 'accounts')), 'the three counted customers owe; the fee customer\'s GH¢ 1,008 is not in the ages');
        $peers = app(RankingService::class)->rankingPeers($this->districtManager('DM001', $this->sowutuom), '2026-07', null, 'all');
        $this->assertSame(21600, collect($peers['kpis']['billing']['rows'])->firstWhere('name', 'Amasaman District')['actual'], 'a peer\'s actual is counted customers only');

        // Customer lists, the account page, growth.
        $arrears = app(ArrearsAgeService::class);
        $this->assertNotContains(self::FEE, array_column($arrears->debtors($rcom, '2026-07', 'all', null, 'all', '', 'balance_due', 'desc', 1)['rows'], 'account_no'));
        $this->assertSame([], $arrears->debtors($rcom, '2026-07', 'all', null, 'disconnected', '', 'balance_due', 'desc', 1)['rows']);
        $this->assertSame([], $arrears->debtors($rcom, '2026-07', 'all', null, 'all', 'Fee Payer', 'balance_due', 'desc', 1)['rows'], 'not even by name');
        $this->assertSame(0, $this->scope()->customers($rcom)->where('account_no', self::FEE)->count());

        $growth = app(CustomerGrowthService::class);
        $month = $growth->month($rcom, '2026-07', 'all');
        $this->assertSame(0, $month['total']['new'], 'the fee customer is new in July but never counted');
        $this->assertSame(0, $month['total']['disconnected_now']);
        $this->assertNotContains(self::FEE, array_column($growth->newCustomers($rcom, '2026-07', 'all', null, 'month', '', 'account_no', 'asc', 1)['rows'], 'account_no'));

        try {
            $arrears->account($rcom, self::FEE, '2026-07');
            $this->fail('a Not counted account must be a 404');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }

        // Screens.
        Livewire::actingAs($rcom)->test(Debtors::class)->assertDontSee('Fee Payer');
        Livewire::actingAs($rcom)->test(CustomerGrowth::class)->assertDontSee('Fee Payer');
        Livewire::actingAs($rcom)->withQueryParams(['segment' => 'all'])->test(Overview::class)->assertDontSee('Reconnection Fee');

        // Exports: the overview (with its breakdown) and the debtors.
        $overview = app(CommercialExportService::class)->overview($rcom, '2026-07', 'all', null);
        $this->assertStringNotContainsString('651', json_encode($overview['tables']));
        $this->assertStringNotContainsString('Reconnection', json_encode($overview['tables']));
        $debtors = app(CommercialExportService::class)->debtors($rcom, '2026-07', 'all', null, 'all', '');
        $this->assertStringNotContainsString(self::FEE, json_encode($debtors));
    }

    public function test_a_category_moved_into_private_is_counted_after_the_rebuild(): void
    {
        $this->publishMonth($this->month('July'));
        $rcom = $this->rcom();
        $this->assertSame(2, $this->kpi()->overview($rcom, '2026-07', 'private')['total']['figures']['accounts']);

        CategoryGroups::save($this->superAdmin(), ['651' => ['name' => 'Reconnection Fee', 'segment' => 'private', 'confirmed' => true]]);

        $this->assertSame(3, $this->kpi()->overview($rcom, '2026-07', 'private')['total']['figures']['accounts'], 'the queued rebuild (sync in tests) counts it now');
        $this->assertSame(1, $this->scope()->customers($rcom)->where('account_no', self::FEE)->count(), 'and its customer row is read');
    }

    public function test_the_breakdown_district_filter(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->month('July'));

        $region = $this->kpi()->breakdown($rcom, '2026-07');
        $amasaman = $this->kpi()->breakdown($rcom, '2026-07', null, $this->amasaman->id);
        $sowutuom = $this->kpi()->breakdown($rcom, '2026-07', null, $this->sowutuom->id);

        $this->assertSame(2, $amasaman['total']['accounts'], 'only Amasaman\'s counted customers');
        $this->assertSame(['611'], array_column($amasaman['blocks'][0]['rows'], 'code'));
        $this->assertSame([], $amasaman['blocks'][1]['rows']);
        $this->assertSame($this->kpi()->district($rcom, $this->amasaman, '2026-07', 'all')['breakdown'], $amasaman, 'the same as the district page\'s block');
        $this->assertSame($region['total']['accounts'], $amasaman['total']['accounts'] + $sowutuom['total']['accounts'], 'All districts = the region');
        $this->assertSame($region['total']['billing'], $amasaman['total']['billing'] + $sowutuom['total']['billing']);

        // Another region's district, the regional office, Head Office: as if they did not exist.
        foreach ([$this->kumasi->id, $this->regionalOffice->id, $this->headOffice->id] as $id) {
            try {
                $this->kpi()->breakdown($rcom, '2026-07', null, $id);
                $this->fail('expected a 404 for district '.$id);
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }

        Livewire::actingAs($rcom)->test(Districts::class)
            ->assertSee('All districts of Accra West')
            ->assertSee('Sales (m3)')
            ->set('district', $this->sowutuom->id)
            ->assertSee('Sowutuom, ')
            ->assertSee('1st Cycle Institution (623)')
            ->assertDontSee('Domestic Metered (611)');

        Livewire::actingAs($rcom)->withQueryParams(['district' => $this->kumasi->id])->test(Districts::class)->assertNotFound();
        Livewire::actingAs($rcom)->withQueryParams(['district' => 'x'])->test(Districts::class)->assertNotFound();

        // A district user has no select: picking a district is a 404, whatever it is.
        $manager = $this->districtManager('DM001', $this->amasaman);
        Livewire::actingAs($manager)->withQueryParams(['district' => $this->sowutuom->id])->test(Districts::class)->assertNotFound();
        Livewire::actingAs($manager)->test(Districts::class)->assertDontSeeHtml('id="breakdown-district"');

        // The export follows the filter.
        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'breakdown', 'format' => 'xlsx', 'month' => '2026-07', 'district' => $this->sowutuom->id]))->assertOk();
        $audit = AuditLog::query()->where('action', 'commercial.export_breakdown_xlsx')->sole();
        $this->assertSame($this->sowutuom->id, $audit->metadata['district_id']);
        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'breakdown', 'format' => 'pdf', 'month' => '2026-07', 'district' => $this->kumasi->id]))->assertNotFound();
        $this->assertSame(['Sowutuom'], array_values(array_filter([app(CommercialExportService::class)->breakdown($rcom, '2026-07', null, $this->sowutuom)['meta']['District']])));
    }

    public function test_no_commercial_screen_service_or_export_names_others_as_a_customer_group(): void
    {
        $folders = [
            app_path('Services/Commercial'),
            app_path('Livewire/Commercial'),
            app_path('Http/Controllers/Commercial'),
            resource_path('views/livewire/commercial'),
            resource_path('views/exports'),
        ];
        $hits = [];

        foreach ($folders as $folder) {
            foreach (File::allFiles($folder) as $file) {
                foreach (preg_split('/\R/', $file->getContents()) as $i => $line) {
                    if (preg_match('/\bOthers\b/', $line)) {
                        $hits[] = $file->getRelativePathname().':'.($i + 1);
                    }
                }
            }
        }

        $this->assertSame([], $hits, 'no "Others" for the customer group');
        $this->assertNotContains('Others', Vocabulary::SEGMENTS);
        $this->assertNotContains('Others', CategoryGroups::GROUPS);
    }
}
