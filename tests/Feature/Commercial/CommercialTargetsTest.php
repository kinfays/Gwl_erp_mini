<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Targets;
use App\Models\AuditLog;
use App\Models\ComTarget;
use App\Services\Commercial\CommercialKpiService;
use App\Services\Commercial\DistrictResolver;
use App\Services\Commercial\TargetService;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CommercialTargetsTest extends CommercialTestCase
{
    public function test_the_rcom_sets_targets_and_the_audit_row_holds_key_names_only(): void
    {
        $rcom = $this->rcom();
        $this->actingAs($rcom);

        $changed = app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['sales' => '240,000', 'billing' => '2,400,000.00', 'collection' => '2,280,000'],
            $this->sowutuom->id => ['sales' => '', 'billing' => '', 'collection' => ''],
        ]);

        $this->assertSame(1, $changed, 'a district left blank has no target and nothing to change');
        $row = ComTarget::query()->where('district_id', $this->amasaman->id)->sole();
        $this->assertSame('240000.000', \App\Services\Commercial\Volume::normalise($row->sales_m3));
        $this->assertSame(240000000, $row->billing_pesewas);

        $audit = AuditLog::query()->where('action', 'commercial.set_targets')->sole();
        $payload = json_encode($audit->toArray());
        $this->assertStringContainsString('billing_pesewas', $payload);
        $this->assertStringNotContainsString('240000', $payload, 'never a value');
    }

    public function test_only_the_regional_office_of_the_region_writes_targets(): void
    {
        $service = app(TargetService::class);

        $this->assertStatus(404, fn () => $service->save($this->rcom(), $this->ashanti->id, 2026, []));
        $this->assertStatus(403, fn () => $service->save($this->officer(), $this->accraWest->id, 2026, []), 'an officer has no manage_targets');
        $this->assertStatus(403, fn () => $service->save($this->rcom('RC009', $this->sowutuom), $this->accraWest->id, 2026, []), 'an RCOM put at a district is read-only');
        $this->assertStatus(404, fn () => $service->save($this->rcom(), $this->accraWest->id, 2026, [$this->kumasi->id => ['sales' => '1']]), 'a district of another region');
        $this->assertStatus(404, fn () => $service->save($this->rcom(), $this->accraWest->id, 2026, [$this->regionalOffice->id => ['sales' => '1']]), 'the regional office has no targets');
    }

    public function test_the_target_maths(): void
    {
        $kpi = app(CommercialKpiService::class);

        $this->assertSame('20000.000', $kpi->monthTarget('sales', '240000.000'));
        $this->assertSame(10000000, $kpi->monthTarget('billing', 120000000));
        $this->assertSame(70000000, $kpi->targetFor('billing', 120000000, 7), 'year to date: annual x months uploaded / 12');
        $this->assertNull($kpi->monthTarget('billing', null), 'no target, no month target');

        $this->assertSame(103.0, $kpi->efficiency(10300000, 120000000));
        $this->assertSame(50.0, $kpi->efficiency('10000.000', '240000.000'));
        $this->assertSame(100.0, $kpi->efficiency('140000.000', '240000.000', 7), 'year to date against 7/12 of the year');
        $this->assertNull($kpi->efficiency(1000, null));
        $this->assertNull($kpi->efficiency(1000, 0), 'null on a zero denominator');

        $targets = [1 => ['sales' => '10.000', 'billing' => 100, 'collection' => null], 2 => ['sales' => '5.500', 'billing' => 50, 'collection' => 7]];
        $this->assertSame('15.500', $kpi->regionTarget('sales', $targets, [1, 2]));
        $this->assertSame(150, $kpi->regionTarget('billing', $targets, [1, 2]));
        $this->assertNull($kpi->regionTarget('collection', $targets, [1, 2]), 'blank unless every district with figures has one');
        $this->assertSame(7, $kpi->regionTarget('collection', $targets, [2]));

        $this->assertSame(1.03, round($kpi->collectionRatio(103, 100), 2));
        $this->assertNull($kpi->collectionRatio(5, 0));
        $this->assertSame('GH¢ 103 collected for every GH¢ 100 billed', $kpi->collectionRatioSentence(1.03));
    }

    public function test_the_targets_screen_saves_and_shows_the_region_total_only_when_complete(): void
    {
        $rcom = $this->rcom();

        $component = Livewire::actingAs($rcom)->test(Targets::class)
            ->assertSee('Amasaman District')
            ->assertDontSee('Kumasi')
            ->assertDontSee('Accra West Regional Office')
            ->assertSee('Not every district has a target');

        foreach ([$this->amasaman, $this->sowutuom, $this->odorkor, $this->darkuman] as $district) {
            $component->set("rows.{$district->id}.billing", '1,000,000');
        }

        $component->set("rows.{$this->amasaman->id}.sales", 'abc')->call('save')->assertHasErrors("rows.{$this->amasaman->id}.sales");
        $component->set("rows.{$this->amasaman->id}.sales", '')->call('save')->assertHasNoErrors()->assertSee('4,000,000.00');

        $this->assertSame(4, ComTarget::query()->count());

        Livewire::actingAs($this->officer())->test(Targets::class)->assertForbidden();
        Livewire::actingAs($this->districtManager('DM001', $this->sowutuom))->test(Targets::class)->assertForbidden();
    }

    public function test_district_names_in_the_file_are_matched_in_one_place(): void
    {
        $resolver = app(DistrictResolver::class);
        $kaneshie = \App\Models\District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Kaneshie/ Awudome District']);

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
