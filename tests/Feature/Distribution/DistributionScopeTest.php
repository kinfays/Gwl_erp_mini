<?php

namespace Tests\Feature\Distribution;

use App\Livewire\Distribution\DistrictYear;
use App\Livewire\Distribution\MonthView;
use App\Models\DistSivReading;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DistributionScopeTest extends DistributionTestCase
{
    public function test_an_officer_reaches_every_district_of_their_region_but_never_head_office_or_the_regional_office(): void
    {
        $officer = $this->officer();

        $this->assertEqualsCanonicalizing(
            [$this->amasaman->id, $this->sowutuom->id, $this->odorkor->id],
            $this->scope()->districts($officer)->pluck('id')->all()
        );

        foreach ([$this->headOffice, $this->regionalOffice, $this->kumasi] as $district) {
            try {
                $this->scope()->findDistrict($officer, $district->id);
                $this->fail($district->district_name.' must be out of reach.');
            } catch (ModelNotFoundException) {
            }
        }

        foreach ([$this->amasaman, $this->sowutuom, $this->odorkor] as $district) {
            $this->siv()->record($officer, $district->id, ['period_month' => '2026-10', 'initial_volume' => '10', 'final_volume' => '20']);
        }

        $this->assertSame(3, DistSivReading::query()->count());
    }

    public function test_another_regions_district_and_reading_answer_404_on_every_door(): void
    {
        $ashantiOfficer = $this->officer('DO900', $this->kumasi);
        [$reading] = $this->recordAmasaman($ashantiOfficer, $this->kumasi, 1);
        $officer = $this->officer();

        $this->actingAs($officer)->get(route('distribution.district', ['district' => $this->kumasi->id]))->assertNotFound();
        $this->actingAs($officer)->get(route('distribution.export.year', ['district' => $this->kumasi->id]))->assertNotFound();
        $this->actingAs($officer)->get(route('distribution.district', ['district' => $this->headOffice->id]))->assertNotFound();

        Livewire::actingAs($officer)->test(MonthView::class)->call('save', $this->kumasi->id)->assertNotFound();
        Livewire::actingAs($officer)->test(DistrictYear::class, ['districtId' => $this->amasaman->id])
            ->call('startEdit', $reading->id)->assertNotFound();

        foreach ([
            fn () => $this->siv()->record($officer, $this->kumasi->id, ['period_month' => '2026-08', 'final_volume' => '10']),
            fn () => $this->siv()->record($officer, $this->headOffice->id, ['period_month' => '2026-08', 'initial_volume' => '1', 'final_volume' => '10']),
            fn () => $this->siv()->void($officer, $reading->id, 'Not mine'),
        ] as $call) {
            try {
                $call();
                $this->fail('Out of reach must be refused.');
            } catch (ModelNotFoundException) {
            }
        }

        $this->assertNull($reading->fresh()->voided_at);
    }

    public function test_a_district_manager_reads_only_their_own_district_and_never_writes(): void
    {
        $officer = $this->officer();
        [$july] = $this->recordAmasaman($officer, null, 1);
        $this->siv()->record($officer, $this->sowutuom->id, ['period_month' => '2026-07', 'initial_volume' => '1', 'final_volume' => '2']);

        $manager = $this->districtManager('DM001', $this->amasaman);

        $this->assertSame([$this->amasaman->id], $this->scope()->districts($manager)->pluck('id')->all());
        $this->assertSame([$july->id], $this->scope()->readings($manager)->pluck('id')->all());
        $this->assertFalse($this->scope()->mayRecord($manager));

        $this->actingAs($manager)->get(route('distribution.home'))->assertRedirect(route('distribution.district', ['district' => $this->amasaman->id]));
        $this->actingAs($manager)->get(route('distribution.district', ['district' => $this->amasaman->id]))->assertOk()->assertSee('3,747,241.44');
        $this->actingAs($manager)->get(route('distribution.district', ['district' => $this->sowutuom->id]))->assertNotFound();

        // The service refuses, whatever the screen shows: no permission at all...
        try {
            $this->siv()->record($manager, $this->amasaman->id, ['period_month' => '2026-08', 'final_volume' => '3,800,000']);
            $this->fail('A district manager must not record.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // ...and even if someone gives them distribution.record_siv, their reach stays read-only.
        $manager->roles()->attach($this->holderRole(['distribution.record_siv']));
        $manager = $manager->fresh();

        try {
            $this->siv()->record($manager, $this->amasaman->id, ['period_month' => '2026-08', 'final_volume' => '3,800,000']);
            $this->fail('A district manager stays read-only.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->expectException(ModelNotFoundException::class);
        $this->siv()->record($manager, $this->sowutuom->id, ['period_month' => '2026-08', 'final_volume' => '3']);
    }

    public function test_head_office_shares_the_region_id_but_sees_no_district_by_default_and_never_writes(): void
    {
        $this->recordAmasaman($this->officer(), null, 1);
        $headOffice = $this->holder('HO001', $this->headOffice, ['distribution.view', 'distribution.record_siv']);

        $this->assertFalse(config('gwl.distribution_head_office_reads_regions'));
        $this->assertSame([], $this->scope()->districts($headOffice)->pluck('id')->all(), 'same region id, still nothing');
        $this->actingAs($headOffice)->get(route('distribution.district', ['district' => $this->amasaman->id]))->assertNotFound();

        $this->expectException(ModelNotFoundException::class);
        $this->siv()->record($headOffice, $this->amasaman->id, ['period_month' => '2026-08', 'final_volume' => '3,800,000']);
    }

    public function test_with_the_switch_on_head_office_reads_every_region_but_still_cannot_write(): void
    {
        config(['gwl.distribution_head_office_reads_regions' => true]);

        $headOffice = $this->holder('HO001', $this->headOffice, ['distribution.view', 'distribution.record_siv']);

        $this->assertEqualsCanonicalizing(
            [$this->amasaman->id, $this->sowutuom->id, $this->odorkor->id, $this->kumasi->id],
            $this->scope()->districts($headOffice)->pluck('id')->all()
        );
        $this->assertSame([$this->kumasi->id], $this->scope()->districtsIn($headOffice, $this->ashanti->id)->pluck('id')->all());

        try {
            $this->siv()->record($headOffice, $this->amasaman->id, ['period_month' => '2026-07', 'initial_volume' => '1', 'final_volume' => '2']);
            $this->fail('Head Office is read-only.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_a_login_with_no_region_or_district_reaches_nothing(): void
    {
        $homeless = $this->homeless('NR001', ['employee', 'distribution_officer']);
        $managerNowhere = $this->homeless('NR002', ['employee', 'district_manager']);

        foreach ([$homeless, $managerNowhere] as $user) {
            $this->assertSame(0, $this->scope()->districts($user)->count());
            $this->assertSame(0, $this->scope()->readings($user)->count());
            $this->assertFalse($this->scope()->canWrite($user));
        }

        $this->expectException(ModelNotFoundException::class);
        $this->siv()->record($homeless, $this->amasaman->id, ['period_month' => '2026-07', 'initial_volume' => '1', 'final_volume' => '2']);
    }

    public function test_super_admin_reaches_every_siv_district_and_writes_in_the_one_named(): void
    {
        $admin = $this->superAdmin();

        $this->assertEqualsCanonicalizing(
            [$this->amasaman->id, $this->sowutuom->id, $this->odorkor->id, $this->kumasi->id],
            $this->scope()->districts($admin)->pluck('id')->all()
        );

        $this->actingAs($admin);
        $reading = $this->siv()->record($admin, $this->kumasi->id, ['period_month' => '2026-10', 'initial_volume' => '5', 'final_volume' => '8']);
        $this->assertSame($this->ashanti->id, $reading->region_id);

        $this->expectException(ModelNotFoundException::class);
        $this->siv()->record($admin, $this->headOffice->id, ['period_month' => '2026-10', 'initial_volume' => '5', 'final_volume' => '8']);
    }

    public function test_an_officer_who_is_also_a_district_manager_keeps_the_officers_region(): void
    {
        $both = $this->person('DO777', $this->amasaman, ['employee', 'district_manager', 'distribution_officer']);

        $this->assertCount(3, $this->scope()->districts($both)->get());
        $this->assertTrue($this->scope()->mayRecord($both));
    }

    /** @param list<string> $permissions */
    private function holderRole(array $permissions): int
    {
        $role = Role::query()->create(['name' => 'extra_'.count($permissions).'_'.uniqid(), 'display_name' => 'Extra', 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));

        return $role->id;
    }
}
