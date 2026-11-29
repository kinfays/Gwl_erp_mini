<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\DistrictPage;
use App\Livewire\Commercial\Districts;
use App\Livewire\Commercial\Overview;
use App\Models\AuditLog;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\TargetService;
use Livewire\Livewire;
use Tests\Support\Commercial\BillingWorkbook;

class CommercialKpiTest extends CommercialTestCase
{
    private function kpi(): CommercialKpiService
    {
        return app(CommercialKpiService::class);
    }

    private function row(array $overview, int $districtId): array
    {
        return collect($overview['districts'])->firstWhere('district_id', $districtId);
    }

    public function test_the_month_by_district_and_segment(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['sales' => '20', 'billing' => '216', 'collection' => '216']]]);

        $private = $this->kpi()->overview($rcom, '2026-07', 'private');
        $amasaman = $this->row($private, $this->amasaman->id);

        $this->assertTrue($private['has_targets']);
        $this->assertSame('20.000', $amasaman['kpis']['sales']['actual']);
        $this->assertSame(21600, $amasaman['kpis']['billing']['actual'], 'two Private customers of GH¢ 108');
        $this->assertSame(10000, $amasaman['kpis']['collection']['actual']);
        $this->assertSame(21600, $amasaman['kpis']['billing']['target'], 'the monthly value itself, GH¢ 216');
        $this->assertSame(259200, $amasaman['kpis']['billing']['year_target'], 'the year = monthly x 12');
        $this->assertSame(100.0, $amasaman['kpis']['billing']['efficiency']);
        $this->assertSame('success', $amasaman['kpis']['billing']['tone']);
        $this->assertSame(46.3, $amasaman['kpis']['collection']['efficiency']);
        $this->assertEqualsWithDelta(100 / 216, $amasaman['collection_ratio'], 0.0001);
        $this->assertNull($this->row($private, $this->sowutuom->id)['kpis']['billing']['efficiency'], 'no target, no efficiency (blank, not 0)');
        $this->assertFalse($this->row($private, $this->darkuman->id)['has_figures'], 'a district not in the file has no figures');

        $others = $this->kpi()->overview($rcom, '2026-07', 'others');
        $this->assertFalse($others['has_targets'], 'Others has no targets and no efficiency');
        $this->assertSame(10800, $this->row($others, $this->amasaman->id)['kpis']['billing']['actual']);
        $this->assertNull($this->row($others, $this->amasaman->id)['kpis']['billing']['efficiency']);
        $this->assertNull($this->row($others, $this->amasaman->id)['kpis']['billing']['target']);

        $all = $this->kpi()->overview($rcom, '2026-07', 'all');
        $this->assertTrue($all['has_targets'], 'All shows the Total (Private + Government) efficiency');
        $this->assertSame(32400, $this->row($all, $this->amasaman->id)['kpis']['billing']['actual']);
        $this->assertNull($this->row($all, $this->amasaman->id)['kpis']['billing']['target'], 'no Government target, so no Total target');
        $this->assertSame(['mda'], $this->row($all, $this->amasaman->id)['kpis']['billing']['target_missing']);
        $this->assertNull($all['total']['kpis']['billing']['efficiency']);
        $this->assertSame(32400 + 20800 + 10800, $all['total']['kpis']['billing']['actual']);
    }

    public function test_year_to_date_last_month_and_the_region_target(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth('June-2026 - June-2026'));
        $this->publishMonth($this->sampleMonth()->route('AMASAMAN', '4602', [BillingWorkbook::customer('100000000009')]));

        $targets = app(TargetService::class);
        $targets->save($rcom, $this->accraWest->id, 2026, [$this->amasaman->id => ['private' => ['billing' => '216']]]);

        $july = $this->kpi()->overview($rcom, '2026-07', 'private');
        $amasaman = $this->row($july, $this->amasaman->id)['kpis']['billing'];

        $this->assertSame(2, $july['ytd_months']);
        $this->assertSame(21600 + 32400, $amasaman['ytd_actual']);
        $this->assertSame(43200, $amasaman['ytd_target'], 'the monthly value x the 2 months uploaded');
        $this->assertSame(125.0, $amasaman['ytd_efficiency']);
        $this->assertSame(50.0, $amasaman['change'], 'GH¢ 324 against GH¢ 216 last month');
        $this->assertSame('2026-06', $july['previous_month']);
        $this->assertFalse($july['gap_before']);
        $this->assertNull($july['total']['kpis']['billing']['target'], 'blank unless every district with figures has a target');

        $targets->save($rcom, $this->accraWest->id, 2026, [$this->sowutuom->id => ['private' => ['billing' => '100']], $this->odorkor->id => ['private' => ['billing' => '100']]]);
        $july = $this->kpi()->overview($rcom, '2026-07', 'private');
        $this->assertSame(21600 + 10000 + 10000, $july['total']['kpis']['billing']['target'], 'Darkuman has no figures this year, so it is not needed');

        // A year with no target has none: 2027 never borrows 2026.
        $this->assertNull($this->kpi()->targetFor('billing', $targets->forYear([$this->amasaman->id], 2027)[$this->amasaman->id]['private']['billing'], 1));
    }

    public function test_a_skipped_month_is_flagged(): void
    {
        $this->publishMonth($this->sampleMonth('May-2026 - May-2026'));
        $this->publishMonth($this->sampleMonth());

        $july = $this->kpi()->overview($this->rcom(), '2026-07', 'private');
        $this->assertSame('2026-05', $july['previous_month']);
        $this->assertTrue($july['gap_before']);
    }

    public function test_the_screens_and_the_reach(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        Livewire::actingAs($rcom)->test(Overview::class)
            ->assertSee('Commercial overview')
            ->assertSee('of target')
            ->assertSee('Districts at a glance')
            ->assertSee('Amasaman District')
            ->set('segment', 'others')
            ->assertDontSee('of target');

        Livewire::actingAs($rcom)->test(Districts::class)->assertSee('Region total')->assertSee('Odorkor');

        $manager = $this->districtManager('DM001', $this->amasaman);
        $this->actingAs($manager)->get(route('commercial.districts'))->assertRedirect(route('commercial.district', ['district' => $this->amasaman->id]));

        Livewire::actingAs($manager)->test(DistrictPage::class, ['districtId' => $this->amasaman->id])
            ->assertSee('Amasaman District 4601')
            ->assertDontSee('Sowutuom District 4601')
            ->assertSee('Routes needing attention');

        Livewire::actingAs($manager)->test(Overview::class)->assertSee('Amasaman District')->assertDontSee('Odorkor');

        Livewire::actingAs($manager)->test(DistrictPage::class, ['districtId' => $this->sowutuom->id])->assertNotFound();
        $this->actingAs($manager)->get(route('commercial.district', ['district' => $this->sowutuom->id]))->assertNotFound();
    }

    public function test_a_route_code_reused_by_two_districts_is_two_routes_on_their_pages(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        $amasaman = $this->kpi()->district($rcom, $this->amasaman, '2026-07', 'private');
        $sowutuom = $this->kpi()->district($rcom, $this->sowutuom, '2026-07', 'private');

        $this->assertSame(['4601'], collect($amasaman['routes'])->pluck('route_code')->all());
        $this->assertSame(21600, $amasaman['routes'][0]['figures']['billing']);
        $this->assertSame(20800, $sowutuom['routes'][0]['figures']['billing'], 'Sowutuom 4601 is its own route');
        $this->assertSame(100.0, $amasaman['routes'][0]['share']);
    }

    public function test_the_exports_are_scoped_and_audited_without_names_or_amounts(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'overview', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();
        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'district', 'format' => 'pdf', 'district' => $this->amasaman->id, 'month' => '2026-07']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'district', 'format' => 'xlsx', 'district' => $this->kumasi->id, 'month' => '2026-07']))->assertNotFound();

        $rows = AuditLog::query()->where('action', 'like', 'commercial.export_%')->get();
        $this->assertCount(2, $rows);
        $payload = json_encode($rows->toArray());
        $this->assertStringContainsString('"rows"', $payload);

        foreach (['Customer 1', '216', '100000000001'] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }

        // A district manager holds no commercial.export.
        $this->actingAs($this->districtManager('DM001', $this->amasaman))->get(route('commercial.export', ['report' => 'overview', 'format' => 'xlsx', 'month' => '2026-07']))->assertForbidden();

        // A Commercial Officer exports what they reach: the region at the regional office, only their own district at a district.
        $this->actingAs($this->officer())->get(route('commercial.export', ['report' => 'overview', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();
        $districtOfficer = $this->officer('CO002', $this->amasaman);
        $this->actingAs($districtOfficer)->get(route('commercial.export', ['report' => 'district', 'format' => 'xlsx', 'district' => $this->amasaman->id, 'month' => '2026-07']))->assertOk();
        $this->actingAs($districtOfficer)->get(route('commercial.export', ['report' => 'district', 'format' => 'xlsx', 'district' => $this->sowutuom->id, 'month' => '2026-07']))->assertNotFound();
    }
}
