<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\CategoryGroupsScreen;
use App\Livewire\Commercial\Debtors;
use App\Livewire\Commercial\DistrictPage;
use App\Livewire\Commercial\Overview;
use App\Models\AuditLog;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\BillingUploadService;
use App\Services\Commercial\CategoryGroups;
use App\Services\Commercial\CommercialBooksVersion;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\Vocabulary;
use App\Support\ErpNavigation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * The customer groups PRIVATE / MDAs / OTHERS (CategoryGroups, the only mapping), Collection = Total Payments, the category
 * breakdown, the rebuild of the facts and the super_admin mapping screen (docs/23-module-commercial.md).
 */
class CategoryGroupsTest extends CommercialTestCase
{
    /** The groups as the Commercial team confirmed them (tests may list codes; the application never does). */
    private const PRIVATE_CODES = ['601', '605', '609', '610', '611', '612', '613', '614', '615', '618', '627', '630', '631', '635', '643'];

    private const MDA_CODES = ['620', '621', '622', '623', '624', '629'];

    private const OTHER_CODES = ['651', '652', '654', '662', '672', '674', '999'];

    private const UNASSIGNED_CODES = ['602', '616', '617', '619', '625', '626', '628', '632', '641', '642', '653'];

    private function kpi(): CommercialKpiService
    {
        return app(CommercialKpiService::class);
    }

    /** One month with a customer in each kind of group: Private 609 + 611, MDA 620, Others 651 and an unmapped 777. */
    private function groupedMonth(string $period = 'July-2026 - July-2026'): BillingWorkbook
    {
        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer('100000000001', ['prev_month_payment' => 20, 'offset_payment' => 5]),
                BillingWorkbook::customer('100000000002', ['service_category' => '609', 'paid_this_month' => 50]),
                BillingWorkbook::customer('100000000003', ['service_category' => '620', 'paid_this_month' => 0, 'previous_balance' => 5000, 'last_pay_date' => new \DateTimeImmutable('2026-01-10')]),
                BillingWorkbook::customer('100000000004', ['service_category' => '651', 'water_charge' => 0, 'rural_water' => 0, 'fire_fighting' => 0, 'service_charge' => 0, 'paid_this_month' => 25]),
                BillingWorkbook::customer('100000000005', ['service_category' => '777', 'paid_this_month' => 0]),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['service_category' => '623', 'paid_this_month' => 10]),
            ]);
    }

    public function test_every_confirmed_code_maps_to_its_group_and_anything_else_is_others(): void
    {
        foreach (self::PRIVATE_CODES as $code) {
            $this->assertSame('private', CategoryGroups::segmentOf($code), $code);
        }

        foreach (self::MDA_CODES as $code) {
            $this->assertSame('mda', CategoryGroups::segmentOf($code), $code);
        }

        foreach (array_merge(self::OTHER_CODES, self::UNASSIGNED_CODES) as $code) {
            $this->assertSame('others', CategoryGroups::segmentOf($code), $code);
            $this->assertTrue(CategoryGroups::isMapped($code), $code.' is in the table');
        }

        $confirmed = DB::table('com_category_groups')->pluck('confirmed', 'code')->map(fn ($v) => (bool) $v);

        foreach (array_merge(self::PRIVATE_CODES, self::MDA_CODES, self::OTHER_CODES) as $code) {
            $this->assertTrue($confirmed[$code], $code.' is confirmed');
        }

        foreach (self::UNASSIGNED_CODES as $code) {
            $this->assertFalse($confirmed[$code], $code.' sits in Others only until someone assigns it');
        }

        $this->assertSame('private', CategoryGroups::segmentOf(' 611.0 '));
        $this->assertSame('others', CategoryGroups::segmentOf('777'));
        $this->assertFalse(CategoryGroups::isMapped('777'));
        $this->assertFalse(CategoryGroups::isMapped(''));
        $this->assertSame('Unknown (777)', CategoryGroups::label('777'));
        $this->assertSame('Unknown', CategoryGroups::label(''));
        $this->assertSame('Bulk Water Sales (601)', CategoryGroups::label('601'));
        $this->assertSame('Unknown (999)', CategoryGroups::label('999'));
    }

    public function test_the_switch_and_old_links(): void
    {
        $this->assertSame(['private', 'mda', 'all'], array_keys(Vocabulary::SEGMENTS), 'Private | Government (MDAs) | All: no Others');
        $this->assertSame(['private', 'mda'], CategoryGroups::countedSegments());
        $this->assertSame('Not counted', CategoryGroups::groupLabel('others'), 'the stored "others" is shown as Not counted, never "Others"');
        $this->assertSame('Government (MDAs)', Vocabulary::segmentLabel('mda'), 'the switch label of the mda group');
        $this->assertSame('Government', Vocabulary::shortLabel('mda'), 'narrow table headings');
        $this->assertSame('Total', Vocabulary::shortLabel('all'));
        $this->assertSame(CategoryGroups::PRIVATE, Vocabulary::PRIVATE, 'one value, written twice only because of Pint');
        $this->assertSame('private', Vocabulary::segment('others'), 'an old ?segment=others link quietly becomes Private');
        $this->assertSame('private', Vocabulary::segment('private'));
        $this->assertSame('mda', Vocabulary::segment('MDAs'));
        $this->assertSame('private', Vocabulary::segment('nonsense'));
        $this->assertSame('private', Vocabulary::segment(null));

        $this->publishMonth($this->groupedMonth());

        Livewire::withQueryParams(['segment' => 'others'])->actingAs($this->rcom())->test(Overview::class)
            ->assertSet('segment', 'private')
            ->assertSee('What is in Private?')
            ->assertDontSee('Others')
            ->assertDontSee('Reconnection Fee (651)');

        Livewire::withQueryParams(['segment' => 'bogus'])->actingAs($this->rcom())->test(Overview::class)
            ->assertSet('segment', 'private')
            ->assertSee('What is in Private?')
            ->assertSee('Bulk Water Sales (601)')
            ->assertDontSee('(611)</option>', false);
    }

    public function test_the_upload_groups_customers_warns_on_unmapped_codes_and_all_is_the_sum(): void
    {
        $upload = $this->publishMonth($this->groupedMonth());

        $warnings = implode(' ', $upload->checks['warnings']);
        $this->assertStringContainsString('Unknown (777), not in the category groups (1 customer)', $warnings, 'an unmapped code is a warning, never a block');
        $this->assertStringContainsString('Reconnection Fee (651) (1 customer)', $warnings, 'a Not counted code is named to the uploader, customers only');
        $this->assertStringNotContainsString('GH', $warnings, 'never an amount');
        $this->assertSame(0, $upload->blocker_count);
        $this->assertSame([
            ['code' => '651', 'label' => 'Reconnection Fee (651)', 'mapped' => true, 'accounts' => 1],
            ['code' => '777', 'label' => 'Unknown (777)', 'mapped' => false, 'accounts' => 1],
        ], $upload->preview['not_counted']);
        $this->assertSame(2, $upload->preview['totals']['segments']['private']['accounts']);
        $this->assertSame(2, $upload->preview['totals']['segments']['mda']['accounts']);
        $this->assertSame(4, $upload->preview['totals']['counted']['accounts'], 'Private + Government');
        $this->assertSame(6, $upload->preview['totals']['accounts'], 'the file\'s own totals keep every row (the reconciliation reads all rows)');

        $rcom = $this->rcom();
        $figures = [];

        foreach (['private', 'mda', 'all'] as $segment) {
            $figures[$segment] = $this->kpi()->overview($rcom, '2026-07', $segment)['total']['figures'];
        }

        $this->assertSame(2, $figures['private']['accounts'], '609 Non Residential now counts as Private');
        $this->assertSame(2, $figures['mda']['accounts'], '620 and 623 are MDAs, in two districts');

        foreach (['accounts', 'billing', 'collection', 'owed', 'closing', 'unbilled', 'estimated', 'disconnected'] as $key) {
            $this->assertSame($figures['private'][$key] + $figures['mda'][$key], $figures['all'][$key], 'All = Private + Government: '.$key);
        }

        $this->assertSame('40.000', $figures['all']['sales'], 'four counted customers of 10 m3 (651 and 777 are not counted)');

        // A district's route facts keep district + code: Sowutuom 4601 (an MDA) is not Amasaman 4601.
        $amasaman = $this->kpi()->district($rcom, $this->amasaman, '2026-07', 'mda');
        $sowutuom = $this->kpi()->district($rcom, $this->sowutuom, '2026-07', 'mda');
        $this->assertSame(1, $amasaman['routes'][0]['figures']['accounts']);
        $this->assertSame(1, $sowutuom['routes'][0]['figures']['accounts']);

        // Customer rows follow the switch through CategoryGroups (the 620 customer owes).
        $debtors = app(ArrearsAgeService::class)->debtors($rcom, '2026-07', 'mda', null, 'all', '', 'balance_due', 'desc', 1)['rows'];
        $this->assertSame(['100000000003', '200000000001'], collect($debtors)->pluck('account_no')->sort()->values()->all());
        $this->assertSame('Security Services (620)', collect($debtors)->firstWhere('account_no', '100000000003')['category_label']);
    }

    public function test_a_private_target_never_counts_for_government(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->groupedMonth());
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '216']]]);

        $private = collect($this->kpi()->overview($rcom, '2026-07', 'private')['districts'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame(21600, $private['kpis']['billing']['actual'], '611 and 609 together');
        $this->assertSame(100.0, $private['kpis']['billing']['efficiency'], 'the target applies to the whole Private group');

        foreach (['mda', 'all'] as $segment) {
            $overview = $this->kpi()->overview($rcom, '2026-07', $segment);
            $this->assertTrue($overview['has_targets'], $segment.': Government and the Total have targets');
            $row = collect($overview['districts'])->firstWhere('district_id', $this->amasaman->id);
            $this->assertNull($row['kpis']['billing']['efficiency'], $segment.': no Government value, so no Government or Total target');
            $this->assertNull($row['kpis']['billing']['target'], $segment);
        }
    }

    public function test_collection_is_total_payments_and_the_ratio_is_null_on_zero_billing(): void
    {
        $this->assertSame(12500, CommercialKpiService::totalPayments(10000, 2000, 500));
        $this->assertSame(10000, CommercialKpiService::totalPayments(10000, null, null), 'a missing part counts as nothing');

        $this->publishMonth($this->groupedMonth());
        $rcom = $this->rcom();

        $private = $this->kpi()->overview($rcom, '2026-07', 'private')['total']['figures'];
        $this->assertSame(10000 + 2000 + 500 + 5000, $private['collection'], 'paid + prev month + offset of 611, plus 609\'s paid');
        $this->assertSame(15000, $private['paid']);
        $this->assertSame(2000, $private['prev_month_payment']);
        $this->assertSame(500, $private['offset_payment']);

        $this->assertNull($this->kpi()->collectionRatio(2500, 0), 'no billing, no ratio (never 0, never an error)');

        // The Not counted 651 (paid GH¢ 25, billed nothing) is in no group, no breakdown and no All figure.
        $amasaman = $this->kpi()->district($rcom, $this->amasaman, '2026-07', 'all');
        $this->assertSame(['private', 'mda'], array_column($amasaman['breakdown']['blocks'], 'segment'));
        $this->assertNotContains('651', array_merge(...array_map(fn ($b) => array_column($b['rows'], 'code'), $amasaman['breakdown']['blocks'])));
        $all = $this->kpi()->overview($rcom, '2026-07', 'all')['total']['figures'];
        $this->assertSame($private['collection'] + $this->kpi()->overview($rcom, '2026-07', 'mda')['total']['figures']['collection'], $all['collection'], 'the fee\'s GH¢ 25 is not in All');
        $this->assertFalse($amasaman['collection_partial']);

        // The customer list shows Total Payments too.
        $row = collect(app(ArrearsAgeService::class)->debtors($rcom, '2026-07', 'private', null, 'all', '', 'balance_due', 'desc', 1)['rows'])->firstWhere('account_no', '100000000001');
        $this->assertSame(12500, $row['paid']);
    }

    public function test_the_category_breakdown_is_laid_out_like_the_company_report_and_scoped(): void
    {
        $this->publishMonth($this->groupedMonth());
        $rcom = $this->rcom();

        $region = $this->kpi()->breakdown($rcom, '2026-07');
        $this->assertSame(['private', 'mda'], array_column($region['blocks'], 'segment'), 'no OTHERS block');
        $this->assertSame(['609', '611'], array_column($region['blocks'][0]['rows'], 'code'), 'in the report\'s order (Non Residential before Domestic Metered)');
        $this->assertSame(['620', '623'], array_column($region['blocks'][1]['rows'], 'code'));
        $this->assertSame(4, $region['total']['accounts'], 'the total is Private + Government');
        $this->assertSame($region['blocks'][0]['total']['billing'] + $region['blocks'][1]['total']['billing'], $region['total']['billing']);
        $this->assertSame(0, $region['unmapped']);

        // A district manager sees only their own district's breakdown.
        $manager = $this->districtManager('DM001', $this->sowutuom);
        $own = $this->kpi()->breakdown($manager, '2026-07');
        $this->assertSame(1, $own['total']['accounts']);
        $this->assertSame(['623'], array_column($own['blocks'][1]['rows'], 'code'));
        $this->assertSame([], $own['blocks'][0]['rows'], 'no Private customers in Sowutuom this month');

        Livewire::actingAs($manager)->test(DistrictPage::class, ['districtId' => $this->sowutuom->id])
            ->assertSee('By category')
            ->assertSee('1st Cycle Institution (623)')
            ->assertSee('Total (Private + Government)')
            ->assertSee('Sales (m3)')
            ->assertDontSee('Volume (m3)')
            ->assertDontSee('Security Services (620)');
    }

    public function test_the_rebuild_splits_old_others_into_mdas_checks_totals_skips_voided_and_is_idempotent(): void
    {
        $upload = $this->publishMonth($this->groupedMonth());
        $before = $this->facts($upload->id);

        // Make it look like the first build: route facts in private / others only, no MDA rows, collection = paid only.
        DB::table('com_route_facts')->where('upload_id', $upload->id)->where('segment', 'mda')->delete();
        DB::table('com_category_facts')->where('upload_id', $upload->id)->where('segment', 'mda')->update(['segment' => 'others']);
        DB::table('com_customer_months')->where('upload_id', $upload->id)->update(['prev_month_payment' => null, 'offset_payment' => null]);
        $this->assertSame(0, collect($this->kpi()->overview($this->rcom(), '2026-07', 'mda')['districts'])->sum(fn ($row) => $row['figures']['accounts'] ?? 0));

        $this->artisan('commercial:rebuild-facts')->assertSuccessful();

        $after = $this->facts($upload->id);
        $this->assertSame($before['route']['mda'] ?? null, $after['route']['mda'] ?? null, 'the MDA routes are back');
        $this->assertSame(2, $after['category']['mda']['accounts']);
        $this->assertSame(2, collect($this->kpi()->overview($this->rcom(), '2026-07', 'mda')['districts'])->sum(fn ($row) => $row['figures']['accounts'] ?? 0));
        $this->assertTrue((bool) $upload->fresh()->collection_partial, 'customer rows without the parts: the month is marked partial');
        $this->assertTrue($this->kpi()->overview($this->rcom(), '2026-07', 'private')['collection_partial']);

        // Idempotent.
        $this->artisan('commercial:rebuild-facts')->assertSuccessful();
        $this->assertSame($after, $this->facts($upload->id));

        // A customer row that no longer adds up to the stored totals aborts THAT upload and leaves its facts alone.
        DB::table('com_customer_months')->where('upload_id', $upload->id)->where('account_no', '100000000001')->update(['month_total' => 1]);
        $results = app(BillingUploadService::class)->rebuildFacts();
        $this->assertSame('failed', $results[0]['status']);
        $this->assertStringContainsString('billing', $results[0]['message']);
        $this->assertSame($after, $this->facts($upload->id));
        $this->artisan('commercial:rebuild-facts', ['--upload' => $upload->id])->assertFailed();

        // A voided upload is skipped.
        app(BillingUploadService::class)->void($this->rcom(), $upload->id, 'Wrong file');
        $voided = app(BillingUploadService::class)->rebuildFacts($upload->id);
        $this->assertSame('skipped', $voided[0]['status']);
        $this->assertSame([], app(BillingUploadService::class)->rebuildFacts(), 'no live upload left');

        $audit = AuditLog::query()->where('action', 'commercial.rebuild_facts')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('Customer', json_encode($audit->toArray()));
    }

    public function test_only_super_admin_edits_the_mapping_and_a_change_is_audited_rebuilt_and_bumps_the_books(): void
    {
        $upload = $this->publishMonth($this->groupedMonth());
        $rcom = $this->rcom();

        $this->actingAs($rcom)->get(route('commercial.categories'))->assertForbidden();
        Livewire::actingAs($rcom)->test(CategoryGroupsScreen::class)->assertForbidden();
        $this->assertStringNotContainsString('commercial.categories', json_encode(app(ErpNavigation::class)->build($rcom, 'commercial')));

        $admin = $this->superAdmin();
        $this->actingAs($admin)->get(route('commercial.categories'))->assertOk()->assertSee('Category groups');
        $version = CommercialBooksVersion::current($this->accraWest->id);

        Livewire::actingAs($admin)->test(CategoryGroupsScreen::class)
            ->assertSet('rows.601.name', 'Bulk Water Sales')
            ->set('rows.609.segment', 'others')
            ->set('newCode', '777')
            ->set('newName', 'Test Category')
            ->set('newSegment', 'mda')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Saved 2 categories');

        $this->assertSame('others', CategoryGroups::segmentOf('609'));
        $this->assertSame('mda', CategoryGroups::segmentOf('777'));
        $this->assertGreaterThan($version, CommercialBooksVersion::current($this->accraWest->id));

        // The facts were rebuilt (the queue runs the job straight away in tests).
        $facts = $this->facts($upload->id);
        $this->assertSame(1, $facts['category']['private']['accounts'], '609 moved to Others');
        $this->assertSame(3, $facts['category']['mda']['accounts'], '777 moved to MDAs');
        $this->assertSame(1, collect($this->kpi()->overview($rcom, '2026-07', 'private')['districts'])->sum(fn ($row) => $row['figures']['accounts'] ?? 0));

        $rows = AuditLog::query()->where('action', 'commercial.category_group')->get();
        $this->assertCount(2, $rows);
        $moved = $rows->first(fn ($row) => ($row->metadata['code'] ?? $row->new_values['code'] ?? null) === '609') ?? $rows->first();
        $text = json_encode($rows->toArray());
        $this->assertStringContainsString('609', $text);
        $this->assertStringContainsString('Private', $text);
        $this->assertStringNotContainsString('Non Residential', $text, 'codes and group names only');
        $this->assertNotNull($moved);

        // Nothing is ever deleted, and a bad group is refused.
        $this->assertSame(41, DB::table('com_category_groups')->count());
        $this->expectException(ValidationException::class);
        CategoryGroups::save($admin, ['611' => ['name' => 'Domestic Metered', 'segment' => 'nowhere', 'confirmed' => true]]);
    }

    public function test_the_mda_view_and_the_things_to_look_at(): void
    {
        $this->publishMonth($this->groupedMonth());
        $rcom = $this->rcom();

        $categories = app(ArrearsAgeService::class)->categorySummary($rcom, '2026-07', 'mda');
        $this->assertSame(['620', '623'], array_column($categories['districts'], 'code'));
        $security = $categories['districts'][0];
        $this->assertSame('Security Services (620)', $security['name']);
        $this->assertSame(1, $security['no_payment_90'], 'last paid in January');

        Livewire::actingAs($rcom)->test(Debtors::class)
            ->set('segment', 'mda')
            ->assertSee('Government (MDAs): who owes, by category')
            ->assertSee('no payment in the last 90 days');

        Livewire::actingAs($rcom)->test(Overview::class)->assertSee('Government (MDAs) have GH¢');

        // The unmapped notice is for the people who may edit the mapping only.
        Livewire::actingAs($rcom)->test(Overview::class)->assertDontSee('Categories not in a group');
        Livewire::actingAs($this->superAdmin())->test(Overview::class)->set('regionId', $this->accraWest->id)->assertSee('Categories not in a group');
    }

    /** The facts of an upload summed per table and group (accounts, billing, collection), for comparisons. */
    private function facts(int $uploadId): array
    {
        $out = [];

        foreach (['route' => 'com_route_facts', 'category' => 'com_category_facts'] as $name => $table) {
            foreach (DB::table($table)->where('upload_id', $uploadId)->selectRaw('segment, SUM(accounts) a, SUM(billing) b, SUM(collection) c, COUNT(*) n')->groupBy('segment')->orderBy('segment')->get() as $row) {
                $out[$name][$row->segment] = ['accounts' => (int) $row->a, 'billing' => (int) $row->b, 'collection' => (int) $row->c, 'rows' => (int) $row->n];
            }
        }

        return $out;
    }
}
