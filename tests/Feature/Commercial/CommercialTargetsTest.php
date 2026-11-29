<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Districts;
use App\Livewire\Commercial\Overview;
use App\Livewire\Commercial\Targets;
use App\Models\AuditLog;
use App\Models\ComDistrictMonthlyTarget;
use App\Models\District;
use App\Services\Commercial\CommercialBooksVersion;
use App\Services\Commercial\CommercialExportService;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\Decimal;
use App\Services\Commercial\DistrictResolver;
use App\Services\Commercial\Money;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\Volume;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * Monthly targets (docs/23-module-commercial.md section 2.2): one value per district, group (Private, Government = mda), KPI
 * and year, the target of every month of that year; Total = Private + Government; year = value x 12; TargetService the only
 * writer; Others never in an efficiency; the old yearly com_targets never read.
 *
 * Every default test customer bills GH¢ 108 (100 + 2 + 1 + 5) on 10 m3 and pays GH¢ 100.
 */
class CommercialTargetsTest extends CommercialTestCase
{
    private function service(): TargetService
    {
        return app(TargetService::class);
    }

    private function kpi(): CommercialKpiService
    {
        return app(CommercialKpiService::class);
    }

    private function row(array $overview, int $districtId): array
    {
        return collect($overview['districts'])->firstWhere('district_id', $districtId);
    }

    /** Amasaman: one Private (611), one Government (620) that pays nothing, one Others (651) that pays 25. Sowutuom: one Government (623). */
    private function groupMonth(string $period = 'July-2026 - July-2026'): BillingWorkbook
    {
        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer('100000000001'),
                BillingWorkbook::customer('100000000002', ['service_category' => '620', 'paid_this_month' => 0]),
                BillingWorkbook::customer('100000000003', ['service_category' => '651', 'paid_this_month' => 25]),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['service_category' => '623']),
            ]);
    }

    public function test_the_rcom_saves_one_monthly_value_per_group_and_the_audit_row_holds_counts_only(): void
    {
        $rcom = $this->rcom();
        $this->actingAs($rcom);
        $before = CommercialBooksVersion::current($this->accraWest->id);

        $changed = $this->service()->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => [
                'private' => ['sales' => '57,104.48', 'billing' => '1,250,000.00', 'collection' => ''],
                'mda' => ['sales' => '900.70'],
            ],
        ]);

        $this->assertSame(3, $changed, 'three cells; a blank that was already blank is no change');
        $this->assertSame(3, ComDistrictMonthlyTarget::query()->count(), 'a blank is no row, never 0');
        $stored = $this->service()->forYear([$this->amasaman->id], 2026)[$this->amasaman->id];
        $this->assertSame('57104.480', $stored['private']['sales']);
        $this->assertSame('900.700', $stored['mda']['sales']);
        $this->assertSame(125000000, $stored['private']['billing']);
        $this->assertNull($stored['private']['collection']);
        $this->assertNull($stored['mda']['billing']);

        $audit = AuditLog::query()->where('action', 'commercial.set_targets')->sole();
        $this->assertSame($this->accraWest->id, $audit->metadata['region_id']);
        $this->assertSame(2026, $audit->metadata['year']);
        $this->assertSame(3, $audit->metadata['cells_changed']);
        $this->assertSame([
            ['segment' => 'private', 'kpi' => 'sales', 'cells' => 1, 'cleared' => 0],
            ['segment' => 'private', 'kpi' => 'billing', 'cells' => 1, 'cleared' => 0],
            ['segment' => 'mda', 'kpi' => 'sales', 'cells' => 1, 'cleared' => 0],
        ], $audit->metadata['changes']);
        $json = json_encode($audit->toArray());
        foreach (['57104', '57,104', '900.7', '125000000', '1,250,000', '1250000'] as $value) {
            $this->assertStringNotContainsString($value, $json, 'the audit row holds no value');
        }

        $this->assertNotSame($before, CommercialBooksVersion::current($this->accraWest->id), 'a save bumps the books version');

        // Clearing a value deletes its row and is audited (cleared).
        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['mda' => ['sales' => '']]]);
        $this->assertSame(2, ComDistrictMonthlyTarget::query()->count());
        $last = AuditLog::query()->where('action', 'commercial.set_targets')->latest('id')->first();
        $this->assertSame([['segment' => 'mda', 'kpi' => 'sales', 'cells' => 1, 'cleared' => 1]], $last->metadata['changes']);

        // Nothing changed: no audit row, no new books version.
        $version = CommercialBooksVersion::current($this->accraWest->id);
        $this->assertSame(0, $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['sales' => '57104.48']]]));
        $this->assertSame(2, AuditLog::query()->where('action', 'commercial.set_targets')->count());
        $this->assertSame($version, CommercialBooksVersion::current($this->accraWest->id));
    }

    public function test_only_the_rcom_of_the_region_and_super_admin_save(): void
    {
        $service = $this->service();
        $values = ['private' => ['sales' => '1']];

        $this->assertStatus(403, fn () => $service->save($this->officer(), $this->accraWest->id, 2026, [$this->amasaman->id => $values]), 'a commercial officer has no manage_targets');
        $this->assertStatus(403, fn () => $service->save($this->officer('CO002', $this->amasaman), $this->accraWest->id, 2026, [$this->amasaman->id => $values]), 'a district-based officer');
        $this->assertStatus(403, fn () => $service->save($this->districtManager('DM001', $this->sowutuom), $this->accraWest->id, 2026, [$this->sowutuom->id => $values]), 'a district manager');
        $this->assertStatus(404, fn () => $service->save($this->rcom(), $this->accraWest->id, 2026, [$this->kumasi->id => $values]), 'another region\'s district id');
        $this->assertStatus(404, fn () => $service->save($this->rcom(), $this->accraWest->id, 2026, [$this->regionalOffice->id => $values]), 'the regional office has no targets');
        $this->assertStatus(404, fn () => $service->save($this->rcom('RC009', $this->ashantiOffice), $this->accraWest->id, 2026, [$this->amasaman->id => $values]), 'another region\'s RCOM');
        $this->assertSame(0, ComDistrictMonthlyTarget::query()->count());

        $this->assertSame(1, $service->save($this->superAdmin(), $this->ashanti->id, 2026, [$this->kumasi->id => $values]), 'super_admin, any region');
    }

    public function test_blank_zero_negative_and_typing_mistakes(): void
    {
        $rcom = $this->rcom();
        $id = $this->amasaman->id;

        try {
            $this->service()->save($rcom, $this->accraWest->id, 2026, [$id => [
                'private' => ['sales' => '0', 'billing' => '-5', 'collection' => '5,7,1'],
                'mda' => ['sales' => '12.3456', 'billing' => '1.234', 'collection' => 'twelve'],
            ]]);
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertStringContainsString('above zero', $errors["{$id}.private.sales"][0], 'zero is refused: blank means no target');
            foreach (['private.billing', 'private.collection', 'mda.sales', 'mda.billing', 'mda.collection'] as $key) {
                $this->assertArrayHasKey("{$id}.{$key}", $errors, $key);
            }
        }

        $this->assertSame(0, ComDistrictMonthlyTarget::query()->count(), 'nothing is saved when one value is wrong');

        // Typed exactly, no float error: 57,104.48 + 900.70 = 58,005.18; year 696,062.16.
        $this->assertSame('57104.480', Volume::fromTyped('57,104.48'));
        $this->assertSame('900.700', Volume::fromTyped('900.70'));
        $this->assertSame('1234.5', Decimal::typed('1 234.5', 3, 12));
        $this->assertNull(Volume::fromTyped('57,10.48'), 'a separator must split groups of three');
        $this->assertSame(125000050, Money::fromTyped('1,250,000.5'));
        $this->assertSame(10, Money::fromTyped('0.10'));
        $this->assertSame('58005.180', $this->kpi()->totalTarget('sales', '57104.480', '900.700'));
        $this->assertSame('696062.160', $this->kpi()->yearTarget('sales', '58005.180'));
        $this->assertSame(125000050 + 10, $this->kpi()->totalTarget('billing', 125000050, 10));
    }

    public function test_the_target_definitions(): void
    {
        $kpi = $this->kpi();
        $stored = ['private' => ['sales' => '57104.480', 'billing' => 21600, 'collection' => null], 'mda' => ['sales' => '900.700', 'billing' => null, 'collection' => null]];

        $this->assertSame('57104.480', $kpi->segmentTarget($stored, 'private', 'sales'), 'the monthly value is the target of any month');
        $this->assertSame('900.700', $kpi->segmentTarget($stored, 'mda', 'sales'));
        $this->assertSame('58005.180', $kpi->segmentTarget($stored, 'all', 'sales'), 'Total = Private + Government');
        $this->assertNull($kpi->segmentTarget($stored, 'all', 'billing'), 'never a partial sum');
        $this->assertSame(['mda'], $kpi->missingTargets($stored, 'billing'));
        $this->assertSame(['private', 'mda'], $kpi->missingTargets($stored, 'collection'));
        $this->assertNull($kpi->segmentTarget($stored, 'others', 'sales'), 'Others has no targets');

        $this->assertSame(259200, $kpi->yearTarget('billing', 21600), 'year = monthly x 12');
        $this->assertSame(64800, $kpi->targetFor('billing', 21600, 3));
        $this->assertNull($kpi->yearTarget('billing', null));

        $this->assertSame(100.0, $kpi->efficiency(21600, 21600));
        $this->assertSame(50.0, $kpi->efficiency(21600, 21600, 2), 'year to date: monthly x months');
        $this->assertNull($kpi->efficiency(21600, null), 'no target, no efficiency');
        $this->assertNull($kpi->efficiency(21600, 0), 'a zero target has no efficiency');
        $this->assertNull($kpi->efficiency(null, 21600));

        $byDistrict = [1 => $stored, 2 => ['private' => ['sales' => '10.000', 'billing' => 100, 'collection' => 7], 'mda' => ['sales' => '1.000', 'billing' => null, 'collection' => 3]]];
        $this->assertSame('57114.480', $kpi->regionTarget('sales', 'private', $byDistrict, [1, 2]));
        $this->assertSame('58016.180', $kpi->regionTarget('sales', 'all', $byDistrict, [1, 2]));
        $this->assertNull($kpi->regionTarget('collection', 'private', $byDistrict, [1, 2]), 'blank unless every district that counts has one');
        $this->assertSame(7, $kpi->regionTarget('collection', 'private', $byDistrict, [2]));
        $this->assertSame(10, $kpi->regionTarget('collection', 'all', $byDistrict, [2]));
    }

    public function test_one_value_for_every_month_year_to_date_counts_uploaded_months_and_editing_changes_past_months(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth('June-2026 - June-2026'));
        $this->publishMonth($this->sampleMonth());
        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '216']]]);

        $june = $this->row($this->kpi()->overview($rcom, '2026-06', 'private'), $this->amasaman->id)['kpis']['billing'];
        $july = $this->row($this->kpi()->overview($rcom, '2026-07', 'private'), $this->amasaman->id)['kpis']['billing'];
        $this->assertSame(21600, $june['target']);
        $this->assertSame(21600, $july['target'], 'the same value every month');
        $this->assertSame(100.0, $july['efficiency']);
        $this->assertSame(43200, $july['ytd_target'], 'only the 2 months with an upload count, not 7');
        $this->assertSame(100.0, $july['ytd_efficiency']);
        $this->assertSame(259200, $july['year_target']);
        $this->assertSame(16.7, $july['year_share'], 'GH¢ 432 of the year\'s GH¢ 2,592');

        $series = $this->kpi()->district($rcom, $this->amasaman, '2026-07', 'private')['series'];
        $this->assertCount(12, $series);
        $this->assertSame(array_fill(0, 12, 21600), array_column($series, 'billing_target'), 'a flat line for the year');

        $version = CommercialBooksVersion::current($this->accraWest->id);
        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '432']]]);
        $this->assertNotSame($version, CommercialBooksVersion::current($this->accraWest->id));
        $june = $this->row($this->kpi()->overview($rcom, '2026-06', 'private'), $this->amasaman->id)['kpis']['billing'];
        $this->assertSame(50.0, $june['efficiency'], 'editing the value changes a month already uploaded');
    }

    public function test_private_government_and_total_efficiency_and_others_never_counted(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->groupMonth());
        $this->service()->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['private' => ['billing' => '108', 'collection' => '100'], 'mda' => ['billing' => '216', 'collection' => '50']],
        ]);

        $private = $this->row($this->kpi()->overview($rcom, '2026-07', 'private'), $this->amasaman->id)['kpis'];
        $mda = $this->row($this->kpi()->overview($rcom, '2026-07', 'mda'), $this->amasaman->id)['kpis'];
        $allView = $this->kpi()->overview($rcom, '2026-07', 'all');
        $all = $this->row($allView, $this->amasaman->id)['kpis'];
        $others = $this->kpi()->overview($rcom, '2026-07', 'others');

        $this->assertSame(100.0, $private['billing']['efficiency']);
        $this->assertSame(50.0, $mda['billing']['efficiency'], 'GH¢ 108 against GH¢ 216');
        $this->assertSame(0.0, $mda['collection']['efficiency'], 'the MDA paid nothing');

        $this->assertSame(32400, $all['billing']['actual'], 'All shows everything, Others included');
        $this->assertSame(21600, $all['billing']['measured'], 'Private + Government');
        $this->assertSame(32400, $all['billing']['target'], 'Total target = 108 + 216');
        $this->assertSame(66.7, $all['billing']['efficiency'], 'Total = (Private + Government actual) / Total target; Others never counts');
        $this->assertSame(10800, $all['billing']['others_excluded'], 'the Others amount left out, for the tooltip');
        $this->assertSame(2500, $all['collection']['others_excluded']);
        $this->assertSame(66.7, $all['collection']['efficiency'], 'GH¢ 100 of GH¢ 150');
        $this->assertSame('Total (Private + Government), Others not included', $allView['efficiency_label']);

        $this->assertFalse($others['has_targets'], 'Others: no target, no efficiency');
        $this->assertNull($this->row($others, $this->amasaman->id)['kpis']['billing']['efficiency']);

        Livewire::actingAs($rcom)->test(Overview::class)
            ->set('segment', 'all')
            ->assertSee('Total (Private + Government), Others not included')
            ->assertSee('GH¢ 108 of Others left out');

        // Without the Government value the Total is blank and says which is missing.
        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['mda' => ['billing' => '']]]);
        $all = $this->row($this->kpi()->overview($rcom, '2026-07', 'all'), $this->amasaman->id)['kpis'];
        $this->assertNull($all['billing']['target']);
        $this->assertNull($all['billing']['efficiency']);
        $this->assertSame(['mda'], $all['billing']['target_missing']);

        // No export prints a target or an efficiency for Others.
        $export = app(CommercialExportService::class)->overview($rcom, '2026-07', 'others', null);
        $this->assertStringNotContainsStringIgnoringCase('target', json_encode($export['tables'][0]['headings']));
        $this->assertStringNotContainsStringIgnoringCase('efficiency', json_encode($export['tables'][0]['headings']));
        $this->assertStringNotContainsString('Others', json_encode(array_map(fn ($t) => $t['headings'], array_slice($export['tables'], 1, 3))), 'the group tables are Private, Government and Total only');
        $this->assertStringContainsString('Government (MDAs) target a month', json_encode($export['tables'][1]['headings']));
    }

    public function test_region_totals_need_every_district_and_targets_not_set_yet(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        $overview = $this->kpi()->overview($rcom, '2026-07', 'private');
        $this->assertFalse($overview['targets_set']);
        Livewire::actingAs($rcom)->test(Overview::class)->assertSee('Targets for 2026 have not been set yet');

        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['sales' => '20']]]);
        $overview = $this->kpi()->overview($rcom, '2026-07', 'private');
        $this->assertTrue($overview['targets_set']);
        $this->assertNull($overview['total']['kpis']['sales']['target'], 'Sowutuom and Odorkor have figures and no target');

        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->sowutuom->id => ['private' => ['sales' => '10']], $this->odorkor->id => ['private' => ['sales' => '5.5']]]);
        $this->assertSame('35.500', $this->kpi()->overview($rcom, '2026-07', 'private')['total']['kpis']['sales']['target'], 'Darkuman has no figures this year, so it is not needed');
    }

    public function test_the_targets_screen_saves_shows_totals_and_copies_last_year_without_saving(): void
    {
        $rcom = $this->rcom();
        $id = $this->amasaman->id;

        $component = Livewire::actingAs($rcom)->test(Targets::class)
            ->assertSee('Monthly targets for 2026')
            ->assertSee('Government (MDAs)')
            ->assertSee('Save targets')
            ->assertSee('Changing a target changes the efficiency of every month of this year')
            // Collection follows Billing in the browser (still its own input, saved as typed).
            ->assertSeeHtml("billingTyped('{$id}', 'private', \$el)")
            ->assertSeeHtml("billingTyped('{$id}', 'mda', \$el)")
            ->assertSee('Collection is filled from Billing as you type')
            ->set("rows.{$id}.private.sales", '57,104.48')
            ->set("rows.{$id}.mda.sales", '900.70')
            ->set("rows.{$id}.private.billing", '0')
            ->call('save')
            ->assertHasErrors("rows.{$id}.private.billing");
        $this->assertSame(0, ComDistrictMonthlyTarget::query()->count());

        $component->set("rows.{$id}.private.billing", '')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('targets-saved')
            ->assertSee('58,005.18')
            ->assertSee('Year (x12) 696,062.16')
            ->assertSee('Not every district has one')
            ->assertSet("rows.{$id}.private.sales", '57,104.48');
        $this->assertSame(2, ComDistrictMonthlyTarget::query()->count());

        // A district with only one of the two says which is missing.
        $this->service()->save($rcom, $this->accraWest->id, 2026, [$this->odorkor->id => ['private' => ['billing' => '100']]]);
        Livewire::actingAs($rcom)->test(Targets::class)->assertSee('Government target missing');

        // Copy last year: fills the inputs, saves nothing.
        Livewire::actingAs($rcom)->withQueryParams(['year' => 2027])->test(Targets::class)
            ->assertSet('year', 2027)
            ->assertSet("rows.{$id}.private.sales", '')
            ->call('copyLastYear')
            ->assertSet("rows.{$id}.private.sales", '57,104.48')
            ->assertSet("rows.{$id}.mda.sales", '900.7')
            ->assertSet('copiedFrom', 2026)
            ->assertDispatched('targets-changed')
            ->assertSee('Nothing is saved until you press Save targets');
        $this->assertSame(0, ComDistrictMonthlyTarget::query()->where('year', 2027)->count(), 'copying saves nothing');
    }

    public function test_everyone_reads_the_targets_but_only_the_rcom_edits(): void
    {
        $rcom = $this->rcom();
        $this->service()->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['private' => ['sales' => '57,104.48']],
            $this->sowutuom->id => ['private' => ['sales' => '1,000']],
        ]);

        Livewire::actingAs($this->officer())->test(Targets::class)
            ->assertSee('57,104.48')
            ->assertSee('set by the regional office')
            ->assertDontSee('Save targets')
            ->assertDontSee("Copy last year's values")
            ->call('save')
            ->assertForbidden();

        Livewire::actingAs($this->officer())->test(Targets::class)->call('copyLastYear')->assertForbidden();

        Livewire::actingAs($this->districtManager('DM001', $this->sowutuom))->test(Targets::class)
            ->assertSee('Sowutuom')
            ->assertSee('1,000')
            ->assertDontSee('Amasaman District')
            ->assertDontSee('57,104.48')
            ->assertDontSee('Save targets');

        $this->actingAs($this->districtManager('DM002', $this->odorkor))->get(route('commercial.targets'))->assertOk();
    }

    public function test_the_districts_page_shows_private_government_and_total(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->groupMonth());
        $this->service()->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['private' => ['sales' => '57,104.48'], 'mda' => ['sales' => '900.70']],
        ]);

        $grid = $this->kpi()->groupGrid($rcom, '2026-07');
        $amasaman = collect($grid['kpis']['sales'])->firstWhere('district_id', $this->amasaman->id);
        $this->assertSame('57104.480', $amasaman['cells']['private']['target']);
        $this->assertSame('900.700', $amasaman['cells']['mda']['target']);
        $this->assertSame('58005.180', $amasaman['cells']['all']['target']);
        $this->assertSame('696062.160', $amasaman['cells']['all']['year_target']);
        $this->assertSame('20.000', $amasaman['cells']['all']['actual'], 'Total actual is Private + Government: Others is left out');
        $this->assertTrue(collect($grid['kpis']['sales'])->last()['is_total']);

        Livewire::actingAs($rcom)->test(Districts::class)
            ->assertSee('Government')
            ->assertSee('Total is always Private + Government')
            ->set('show', 'target')
            ->assertSee('57,104.48')
            ->assertSee('900.70')
            ->assertSee('58,005.18')
            ->set('show', 'efficiency')
            ->assertSee('%');
    }

    public function test_rankings_per_group(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->groupMonth());
        $this->service()->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['private' => ['billing' => '108'], 'mda' => ['billing' => '108']],
            $this->sowutuom->id => ['mda' => ['billing' => '216']],
        ]);
        $manager = $this->districtManager('DM001', $this->sowutuom);
        $rankings = app(RankingService::class);

        $mda = $rankings->rankingPeers($manager, '2026-07', null, 'mda');
        $this->assertSame('mda', $mda['group']);
        $this->assertSame(['Amasaman District', 'Sowutuom'], array_slice(array_column($mda['kpis']['billing']['rows'], 'name'), 0, 2));
        $this->assertSame([1, 2], array_slice(array_column($mda['kpis']['billing']['rows'], 'rank'), 0, 2));
        $this->assertSame('You are 2nd of 2 on billing.', $mda['kpis']['billing']['sentence']);

        $total = $rankings->rankingPeers($manager, '2026-07', null, 'all');
        $amasaman = collect($total['kpis']['billing']['rows'])->firstWhere('name', 'Amasaman District');
        $this->assertSame(21600, $amasaman['actual'], 'the Total ranking shows Private + Government, never Others');
        $this->assertSame(21600, $amasaman['target']);
        $this->assertSame(100.0, $amasaman['efficiency']);
        $this->assertNull(collect($total['kpis']['billing']['rows'])->firstWhere('name', 'Sowutuom')['rank'], 'no Private target, so no Total: by actual only');

        foreach ([$mda, $total, $rankings->rankingPeers($manager, '2026-07')] as $ranking) {
            foreach ($ranking['kpis'] as $board) {
                foreach ($board['rows'] as $row) {
                    $this->assertSame(RankingService::COLUMNS, array_keys($row), 'nothing else leaks');
                }
            }
        }

        $this->assertSame('private', $rankings->rankingPeers($manager, '2026-07', null, 'others')['group'], 'Others is never a ranking');
    }

    public function test_the_old_yearly_table_is_never_read(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());
        DB::table('com_targets')->insert(['region_id' => $this->accraWest->id, 'district_id' => $this->amasaman->id, 'year' => 2026, 'sales_m3' => 240, 'billing_pesewas' => 259200, 'collection_pesewas' => 259200, 'created_at' => now(), 'updated_at' => now()]);

        $amasaman = $this->row($this->kpi()->overview($rcom, '2026-07', 'private'), $this->amasaman->id);
        $this->assertNull($amasaman['kpis']['billing']['target'], 'the old yearly figure is not converted or read');
        $this->assertNull($amasaman['kpis']['billing']['efficiency']);

        foreach (array_merge(File::allFiles(app_path()), File::allFiles(resource_path('views'))) as $file) {
            $text = $file->getContents();
            $this->assertStringNotContainsString("'com_targets'", $text, $file->getRelativePathname());
            $this->assertDoesNotMatchRegularExpression('/\bComTarget\b/', $text, $file->getRelativePathname());
        }
    }

    public function test_district_names_in_the_file_are_matched_in_one_place(): void
    {
        $resolver = app(DistrictResolver::class);
        $kaneshie = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Kaneshie/ Awudome District']);

        $this->assertSame($this->amasaman->id, $resolver->district($this->accraWest->id, 'AMASAMAN')['district']?->id);
        $this->assertSame($this->darkuman->id, $resolver->district($this->accraWest->id, 'DARKUMAN/GBAWE')['district']?->id);
        $this->assertSame($kaneshie->id, $resolver->district($this->accraWest->id, 'KANESHIE')['district']?->id, 'one part of a slashed name');
        $this->assertNull($resolver->district($this->accraWest->id, 'KUMASI')['district'], 'never another region');
        $this->assertNull($resolver->district($this->accraWest->id, 'NOWHERE')['district']);
        $this->assertStringContainsString('does not match', $resolver->district($this->accraWest->id, 'NOWHERE')['message']);

        config(['gwl.commercial_district_aliases' => ['NOWHERE' => 'Odorkor']]);
        $this->assertSame($this->odorkor->id, app(DistrictResolver::class)->district($this->accraWest->id, 'NOWHERE')['district']?->id);

        $this->assertSame($this->accraWest->id, $resolver->region('ACCRA WEST')?->id);
        $this->assertNull($resolver->region('VOLTA'));
    }

    private function assertStatus(int $status, callable $action, string $message = ''): void
    {
        try {
            $action();
            $this->fail('expected '.$status.' '.$message);
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode(), $message);
        }
    }
}
