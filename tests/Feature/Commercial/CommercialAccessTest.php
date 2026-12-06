<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Overview;
use App\Models\ModuleAccess;
use App\Models\Role;
use App\Services\Uac\RoleGrantPolicy;
use App\Support\ErpNavigation;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CommercialAccessTest extends CommercialTestCase
{
    public function test_the_grants_and_the_module_access(): void
    {
        $expected = [
            // commercial.view_nrw: migration 2026_11_29_000002_seed_nrw_permissions (NRW, read-only).
            // commercial.use_agent: migration 2026_12_06_000002_seed_agent_permissions (the assistant, read-only).
            // commercial.view_customer_details: migration 2026_12_06_000004 (names in assistant report files).
            'regional_commercial_manager' => ['commercial.export', 'commercial.manage_targets', 'commercial.upload', 'commercial.use_agent', 'commercial.view', 'commercial.view_customer_details', 'commercial.view_customers', 'commercial.view_nrw'],
            'commercial_officer' => ['commercial.export', 'commercial.upload', 'commercial.use_agent', 'commercial.view', 'commercial.view_customer_details', 'commercial.view_customers', 'commercial.view_nrw'],
            'district_manager' => ['commercial.use_agent', 'commercial.view', 'commercial.view_customer_details', 'commercial.view_customers', 'commercial.view_nrw'],
        ];

        foreach ($expected as $name => $permissions) {
            $role = Role::query()->where('name', $name)->firstOrFail();
            $this->assertSame($permissions, $role->permissions()->where('module', 'commercial')->orderBy('name')->pluck('name')->all(), $name);
            $this->assertTrue((bool) ModuleAccess::query()->where('role_id', $role->id)->where('module', 'commercial')->value('can_access'), $name);
        }

        foreach (['hr_region', 'hr_headoffice', 'employee', 'distribution_officer'] as $name) {
            $role = Role::query()->where('name', $name)->firstOrFail();
            $this->assertFalse((bool) ModuleAccess::query()->where('role_id', $role->id)->where('module', 'commercial')->value('can_access'), $name);
        }
    }

    public function test_the_roles_fit_their_location(): void
    {
        $policy = app(RoleGrantPolicy::class);
        $rcom = Role::query()->where('name', 'regional_commercial_manager')->firstOrFail();
        $officer = Role::query()->where('name', 'commercial_officer')->firstOrFail();

        $this->assertTrue((bool) $rcom->ict_assignable);
        $this->assertTrue((bool) $officer->ict_assignable);

        $this->assertNull($policy->locationDenial($rcom, $this->employee('E1', $this->regionalOffice)));
        $this->assertNotNull($policy->locationDenial($rcom, $this->employee('E2', $this->sowutuom)), 'RCOM is a regional office role');
        $this->assertNotNull($policy->locationDenial($rcom, $this->employee('E3', $this->headOffice)));

        $this->assertNull($policy->locationDenial($officer, $this->employee('E4', $this->regionalOffice)));
        $this->assertNull($policy->locationDenial($officer, $this->employee('E5', $this->sowutuom)), 'an officer may sit in a district');
        $this->assertNotNull($policy->locationDenial($officer, $this->employee('E6', $this->headOffice)));
    }

    public function test_who_opens_what(): void
    {
        $this->actingAs($this->rcom())->get(route('commercial.home'))->assertOk();
        $this->actingAs($this->rcom())->get(route('commercial.targets'))->assertOk();
        $this->actingAs($this->officer())->get(route('commercial.targets'))->assertOk(); // read-only: everyone with commercial.view reads the targets
        $this->actingAs($this->districtManager('DM001', $this->sowutuom))->get(route('commercial.home'))->assertOk();

        // Without the module, the module middleware sends them back to the dashboard (the app-wide behaviour).
        $this->actingAs($this->person('E001', $this->sowutuom))->get(route('commercial.home'))->assertRedirect('/dashboard');

        $sidebar = collect(app(ErpNavigation::class)->build($this->districtManager('DM001', $this->sowutuom), 'commercial')['sidebar'])->pluck('label')->all();
        $this->assertContains('Overview', $sidebar);
        $this->assertNotContains('Uploads', $sidebar);
        $this->assertContains('Monthly targets', $sidebar, 'everyone reads the targets of their reach');

        $sidebar = collect(app(ErpNavigation::class)->build($this->rcom(), 'commercial')['sidebar'])->pluck('label')->all();
        $this->assertContains('Uploads', $sidebar);
        $this->assertContains('Monthly targets', $sidebar);
    }

    public function test_the_flag_defaults_to_off_and_hides_the_module(): void
    {
        $this->assertTrue(config('gwl.commercial_module_enabled'), 'phpunit.xml switches it on so the suite always runs');
        $this->assertStringContainsString('GWL_COMMERCIAL_MODULE_ENABLED=false', file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString("env('GWL_COMMERCIAL_MODULE_ENABLED', false)", file_get_contents(base_path('config/gwl.php')));
        $this->assertStringContainsString("env('GWL_COMMERCIAL_HEAD_OFFICE_READS_REGIONS', false)", file_get_contents(base_path('config/gwl.php')));

        config(['gwl.commercial_module_enabled' => false]);
        $rcom = $this->rcom();

        $this->assertNotContains('commercial', collect(app(ErpNavigation::class)->build($rcom, 'leave')['modules'])->pluck('slug')->all());
        $this->actingAs($rcom);
        $this->assertNotContains('commercial', collect(dashboardModules())->pluck('slug')->all());

        $this->withoutExceptionHandling();
        $this->expectException(NotFoundHttpException::class);
        Livewire::actingAs($rcom)->test(Overview::class);
    }

    public function test_with_the_flag_off_the_routes_do_not_exist(): void
    {
        $this->assertTrue(Route::has('commercial.home'), 'sanity: registered while the flag is on');

        $this->setFlag('false');
        $this->refreshApplication();

        try {
            $this->assertFalse(config('gwl.commercial_module_enabled'));

            foreach (array_keys(Route::getRoutes()->getRoutesByName()) as $name) {
                $this->assertStringStartsNotWith('commercial.', $name);
            }

            $this->get('/commercial')->assertNotFound();
        } finally {
            $this->setFlag('true');
        }
    }

    private function setFlag(string $value): void
    {
        $_ENV['GWL_COMMERCIAL_MODULE_ENABLED'] = $value;
        $_SERVER['GWL_COMMERCIAL_MODULE_ENABLED'] = $value;
        putenv('GWL_COMMERCIAL_MODULE_ENABLED='.$value);
    }
}
