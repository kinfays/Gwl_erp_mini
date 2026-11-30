<?php

namespace Tests\Feature\Distribution;

use App\Models\ModuleAccess;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Uac\RoleGrantPolicy;
use App\Support\ErpNavigation;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DistributionPermissionsTest extends DistributionTestCase
{
    public function test_the_grants_are_officer_all_three_and_district_manager_view_only(): void
    {
        $holds = fn (string $role) => Role::query()->where('name', $role)->firstOrFail()->permissions()->where('module', 'distribution')->orderBy('name')->pluck('name')->all();
        $module = fn (string $role) => (bool) ModuleAccess::query()->where('role_id', Role::query()->where('name', $role)->value('id'))->where('module', 'distribution')->value('can_access');

        // distribution.view_nrw: migration 2026_11_29_000002_seed_nrw_permissions (NRW, volumes only, read-only).
        $this->assertSame(['distribution.export', 'distribution.record_siv', 'distribution.view', 'distribution.view_nrw'], Permission::query()->where('module', 'distribution')->orderBy('name')->pluck('name')->all());
        $this->assertSame(['distribution.export', 'distribution.record_siv', 'distribution.view', 'distribution.view_nrw'], $holds('distribution_officer'));
        $this->assertSame(['distribution.view', 'distribution.view_nrw'], $holds('district_manager'));
        $this->assertTrue($module('distribution_officer'));
        $this->assertTrue($module('district_manager'));
        $this->assertFalse(Permission::query()->where('name', 'distribution.manage_supply_points')->exists());
    }

    public function test_no_other_role_is_given_the_module(): void
    {
        foreach (['hr_region', 'hr_headoffice', 'employee', 'admin', 'transport_manager', 'regional_chief_manager'] as $name) {
            $role = Role::query()->where('name', $name)->firstOrFail();
            $this->assertFalse((bool) ModuleAccess::query()->where('role_id', $role->id)->where('module', 'distribution')->value('can_access'), $name);
            $this->assertSame(0, $role->permissions()->where('module', 'distribution')->count(), $name);
        }
    }

    public function test_both_roles_are_regional_and_refused_to_head_office_staff(): void
    {
        $policy = app(RoleGrantPolicy::class);

        foreach (['distribution_officer', 'district_manager'] as $i => $name) {
            $role = Role::query()->where('name', $name)->firstOrFail();
            $this->assertContains($name, RoleGrantPolicy::REGIONAL_ROLES);
            $this->assertNull($policy->locationDenial($role, $this->employee('EA'.$i, $this->sowutuom)));
            $this->assertNotNull($policy->locationDenial($role, $this->employee('EB'.$i, $this->headOffice)));
        }
    }

    public function test_who_opens_what(): void
    {
        $officer = $this->officer();
        $employee = $this->person('E001', $this->sowutuom);

        $this->actingAs($officer)->get(route('distribution.home'))->assertOk();
        $this->actingAs($officer)->get(route('distribution.district', ['district' => $this->sowutuom->id]))->assertOk();

        // Without the module, the module middleware sends them back to the dashboard (the app-wide behaviour).
        $this->actingAs($employee)->get(route('distribution.home'))->assertRedirect('/dashboard');
    }

    public function test_a_regional_viewer_reads_their_region_without_entry_or_export(): void
    {
        $viewer = $this->holder('V001', $this->sowutuom, ['distribution.view']);

        $this->assertCount(3, $this->scope()->districts($viewer)->get(), 'a regional holder of view reads the region');
        $this->assertFalse($this->scope()->mayRecord($viewer));

        $this->actingAs($viewer)->get(route('distribution.home'))->assertOk()->assertDontSee('wire:click="save(', false);
        $this->actingAs($viewer)->get(route('distribution.export.year', ['district' => $this->sowutuom->id]))->assertForbidden();

        try {
            $this->siv()->record($viewer, $this->sowutuom->id, ['period_month' => '2026-07', 'initial_volume' => '1', 'final_volume' => '2']);
            $this->fail('The service must refuse without distribution.record_siv.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_the_sidebar_and_home_card_follow_the_permissions(): void
    {
        $navigation = app(ErpNavigation::class);
        $labels = fn ($user) => collect($navigation->build($user, 'distribution')['sidebar'])->pluck('label')->all();

        // "Non-revenue water" (distribution.view_nrw) is there because the Commercial module is on in the tests too.
        $this->assertSame(['Supply input volumes', 'Non-revenue water'], $labels($this->officer()));
        $this->assertSame(['Supply input volumes', 'Non-revenue water'], $labels($this->districtManager('DM001', $this->amasaman)));

        $this->actingAs($this->districtManager('DM001', $this->amasaman));
        $this->assertContains('distribution', collect(dashboardModules())->pluck('slug')->all());

        $this->actingAs($this->person('E001', $this->sowutuom));
        $this->assertNotContains('distribution', collect(dashboardModules())->pluck('slug')->all());
    }
}
