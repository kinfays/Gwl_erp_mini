<?php

namespace Tests\Feature\Distribution;

use App\Livewire\Distribution\MonthView;
use App\Models\District;
use App\Models\DistSivReading;
use App\Support\ErpNavigation;
use Database\Seeders\DistributionDemoSeeder;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DistributionFeatureFlagTest extends DistributionTestCase
{
    public function test_the_flag_defaults_to_off_and_is_on_in_the_test_suite(): void
    {
        $this->assertTrue(config('gwl.distribution_module_enabled'), 'phpunit.xml switches it on so the suite always runs');

        $envExample = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString('GWL_DISTRIBUTION_MODULE_ENABLED=false', $envExample);
        $this->assertStringContainsString('GWL_DISTRIBUTION_HEAD_OFFICE_READS_REGIONS=false', $envExample);

        $config = file_get_contents(base_path('config/gwl.php'));
        $this->assertStringContainsString("env('GWL_DISTRIBUTION_MODULE_ENABLED', false)", $config);
        $this->assertStringContainsString("env('GWL_DISTRIBUTION_HEAD_OFFICE_READS_REGIONS', false)", $config);
    }

    public function test_with_the_flag_off_the_module_is_hidden_and_the_components_refuse_to_mount(): void
    {
        config(['gwl.distribution_module_enabled' => false]);
        $officer = $this->officer('DO001', $this->sowutuom);

        $modules = collect(app(ErpNavigation::class)->build($officer, 'leave')['modules'])->pluck('slug')->all();
        $this->assertNotContains('distribution', $modules);

        $this->actingAs($officer);
        $this->assertNotContains('distribution', collect(dashboardModules())->pluck('slug')->all());

        $this->withoutExceptionHandling();
        $this->expectException(NotFoundHttpException::class);
        Livewire::actingAs($officer)->test(MonthView::class);
    }

    public function test_with_the_flag_off_the_routes_do_not_exist(): void
    {
        $this->assertTrue(Route::has('distribution.home'), 'sanity: registered while the flag is on');

        $this->rebuildApplicationWithFlag('false');

        try {
            $this->assertFalse(config('gwl.distribution_module_enabled'));

            foreach (['distribution.home', 'distribution.district', 'distribution.export.month', 'distribution.export.year'] as $name) {
                $this->assertFalse(Route::has($name), "{$name} must not be registered when GWL_DISTRIBUTION_MODULE_ENABLED is false");
            }

            $this->get('/distribution')->assertNotFound();
            $this->get('/distribution/districts/1')->assertNotFound();
        } finally {
            $this->restoreFlag();
        }
    }

    public function test_the_local_demo_seeder_records_amasaman_through_the_services(): void
    {
        $this->superAdmin();
        $this->seed(DistributionDemoSeeder::class);
        $this->seed(DistributionDemoSeeder::class);

        $amasaman = District::query()->where('district_name', 'Amasaman District')->sole();
        $this->assertSame(
            ['55047.370', '57688.280', '70024.500', '61569.632'],
            DistSivReading::query()->where('district_id', $amasaman->id)->orderBy('period_month')->pluck('volume_supplied')->all(),
            'run twice, recorded once'
        );
        $this->assertSame(2, DistSivReading::query()->whereHas('district', fn ($q) => $q->where('district_name', 'Sowutuom District'))->count());
    }

    /** Boot a fresh application whose GWL_DISTRIBUTION_MODULE_ENABLED is $value, so routes register (or not) at boot. */
    private function rebuildApplicationWithFlag(string $value): void
    {
        $_ENV['GWL_DISTRIBUTION_MODULE_ENABLED'] = $value;
        $_SERVER['GWL_DISTRIBUTION_MODULE_ENABLED'] = $value;
        putenv('GWL_DISTRIBUTION_MODULE_ENABLED='.$value);

        $this->refreshApplication();
    }

    private function restoreFlag(): void
    {
        $_ENV['GWL_DISTRIBUTION_MODULE_ENABLED'] = 'true';
        $_SERVER['GWL_DISTRIBUTION_MODULE_ENABLED'] = 'true';
        putenv('GWL_DISTRIBUTION_MODULE_ENABLED=true');
    }
}
