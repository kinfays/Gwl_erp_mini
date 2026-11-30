<?php

namespace Tests\Feature\Commercial;

use App\Exports\Shared\TitledReportExport;
use App\Livewire\Commercial\Nrw as CommercialNrw;
use App\Livewire\Commercial\Overview;
use App\Livewire\Distribution\Nrw as DistributionNrw;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Commercial\NrwService;
use App\Services\Distribution\SivService;
use App\Support\ErpNavigation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who sees which NRW, on which screen (each module's own scope), the ranking's columns, the exports and the cache.
 */
class NrwAccessTest extends NrwTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->publishMonth($this->nrwMonth());
        $this->recordSiv($this->amasaman, '2026-07', '1100', '1000'); // ok, 70 %
        $this->recordSiv($this->sowutuom, '2026-07', '540', '500');   // ok, 50 %
        $this->recordSiv($this->darkuman, '2026-07', '200', '100');   // ok, 60 %
        // Odorkor: no supply entered.
    }

    private function districtIds(array $report): array
    {
        return collect($report['rows'])->pluck('district_id')->sort()->values()->all();
    }

    public function test_commercial_screen_reach_follows_commercial_scope(): void
    {
        $region = [$this->sowutuom->id, $this->odorkor->id, $this->amasaman->id, $this->darkuman->id];
        sort($region);

        $this->assertSame($region, $this->districtIds($this->nrw()->report($this->rcom(), NrwService::REACH_COMMERCIAL, null, '2026-07')));
        $this->assertSame($region, $this->districtIds($this->nrw()->report($this->superAdmin(), NrwService::REACH_COMMERCIAL, $this->accraWest->id, '2026-07')));
        // A district user (district manager; a district-based officer) reads only their own district.
        $this->assertSame([$this->amasaman->id], $this->districtIds($this->nrw()->report($this->districtManager('DM001', $this->amasaman), NrwService::REACH_COMMERCIAL, null, '2026-07')));
        $this->assertSame([$this->sowutuom->id], $this->districtIds($this->nrw()->report($this->officer('CO002', $this->sowutuom), NrwService::REACH_COMMERCIAL, null, '2026-07')));
        // Head Office (default) and a login without an employee: nothing.
        $this->assertSame([], $this->nrw()->report($this->person('HO001', $this->headOffice, ['employee', 'commercial_officer']), NrwService::REACH_COMMERCIAL, null, '2026-07')['rows']);
        $this->assertSame([], $this->nrw()->report($this->homeless('NOEMP', ['commercial_officer']), NrwService::REACH_COMMERCIAL, null, '2026-07')['rows']);
    }

    public function test_distribution_screen_reach_follows_distribution_scope_and_carries_volumes_only(): void
    {
        $officer = $this->distOfficer();
        $report = $this->nrw()->report($officer, NrwService::REACH_DISTRIBUTION, null, '2026-07');

        $region = [$this->sowutuom->id, $this->odorkor->id, $this->amasaman->id, $this->darkuman->id];
        sort($region);
        $this->assertSame($region, $this->districtIds($report));
        $this->assertFalse($report['money']);

        foreach (array_merge($report['rows'], [$report['total']]) as $row) {
            foreach (NrwService::COMMERCIAL_ONLY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $row, 'no money and no estimated share on the Distribution view');
            }
        }

        $this->assertSame([$this->amasaman->id], $this->districtIds($this->nrw()->report($this->person('DM002', $this->amasaman, ['employee', 'district_manager']), NrwService::REACH_DISTRIBUTION, null, '2026-07')));
        $this->assertSame([], $this->nrw()->report($this->person('HO002', $this->headOffice, ['employee', 'distribution_officer']), NrwService::REACH_DISTRIBUTION, null, '2026-07')['rows']);
        $this->assertSame([], $this->nrw()->report($this->homeless('NOEMP2', ['distribution_officer']), NrwService::REACH_DISTRIBUTION, null, '2026-07')['rows']);
        $this->assertCount(4, $this->nrw()->report($this->superAdmin(), NrwService::REACH_DISTRIBUTION, $this->accraWest->id, '2026-07')['rows']);
    }

    public function test_the_screens_answer_404_on_a_sibling_district_and_the_distribution_only_user_never_reaches_commercial(): void
    {
        $manager = $this->districtManager('DM001', $this->amasaman);

        Livewire::actingAs($manager)->test(CommercialNrw::class)->assertOk()->assertSee('Amasaman District');
        Livewire::actingAs($manager)->withQueryParams(['district' => $this->sowutuom->id])->test(CommercialNrw::class)->assertNotFound();
        Livewire::actingAs($manager)->withQueryParams(['district' => $this->sowutuom->id])->test(DistributionNrw::class)->assertNotFound();

        // A Distribution-only officer: no Commercial module, no commercial.view_nrw.
        $officer = $this->distOfficer();
        $this->actingAs($officer)->get(route('commercial.nrw'))->assertRedirect('/dashboard');
        $this->actingAs($officer)->get(route('distribution.nrw'))->assertOk();
        $this->actingAs($officer)->get(route('commercial.export.nrw', ['format' => 'xlsx', 'month' => '2026-07']))->assertRedirect('/dashboard');
    }

    public function test_the_distribution_view_shows_no_money_customers_or_estimated_share(): void
    {
        Livewire::actingAs($this->distOfficer())->test(DistributionNrw::class)
            ->assertOk()
            ->assertSee('Amasaman District')
            ->assertSee('70.0')
            ->assertDontSee('GH¢')
            ->assertDontSee('Value of water lost')
            ->assertDontSee('Estimated bills')
            ->assertDontSee('Customer 1000');

        Livewire::actingAs($this->rcom())->test(CommercialNrw::class)
            ->assertOk()
            ->assertSee('Value of water lost')
            ->assertSee('756.00'); // 75,600 pesewas
    }

    public function test_view_nrw_without_commercial_view_gets_volumes_only(): void
    {
        $viewer = $this->holder('NRW01', $this->regionalOffice, ['commercial.view_nrw']);
        $report = $this->nrw()->report($viewer, NrwService::REACH_COMMERCIAL, null, '2026-07');

        $this->assertFalse($report['money']);
        $this->assertArrayNotHasKey('value_lost', $this->rowOf($report, $this->amasaman));
        $this->assertArrayNotHasKey('billed_rate', $report['total']);
        $this->assertArrayHasKey('estimated_share', $this->rowOf($report, $this->amasaman));
        Livewire::actingAs($viewer)->test(CommercialNrw::class)->assertOk()->assertDontSee('Value of water lost');
    }

    public function test_the_ranking_is_ok_districts_lowest_first_and_peers_carry_only_name_percent_and_rank(): void
    {
        $manager = $this->districtManager('DM001', $this->amasaman);
        $ranking = $this->nrw()->rankingPeers($manager, '2026-07');

        // Sowutuom 50 %, Darkuman 60 %, Amasaman 70 %; Odorkor (no supply), Head Office and the regional office are not in it.
        $this->assertSame(['Sowutuom', 'Darkuman/ Gbawe District', 'Amasaman District'], array_column($ranking['rows'], 'name'));
        $this->assertSame([1, 2, 3], array_column($ranking['rows'], 'rank'));
        $this->assertSame([50.0, 60.0, 70.0], array_column($ranking['rows'], 'nrw_pct'));
        $this->assertSame('You are 3rd of 3 on NRW (lowest is best).', $ranking['sentence']);

        foreach ($ranking['rows'] as $row) {
            $this->assertSame(NrwService::RANK_COLUMNS, array_keys($row), 'nothing else about a peer');
        }

        $this->assertSame(['month', 'region_name', 'rows', 'sentence'], array_keys($ranking));
        $this->assertNotContains('Head Office', array_column($ranking['rows'], 'name'));
        $this->assertNotContains('Accra West Regional Office', array_column($ranking['rows'], 'name'));
        $this->assertNotContains('Odorkor', array_column($ranking['rows'], 'name'));
    }

    public function test_the_commercial_export_is_audited_capped_and_keeps_text_as_text(): void
    {
        Excel::fake();
        $rcom = $this->rcom();

        $this->actingAs($rcom)->get(route('commercial.export.nrw', ['format' => 'xlsx', 'month' => '2026-07']))->assertOk();

        Excel::assertDownloaded('commercial_nrw_accra-west_2026-07.xlsx', function (TitledReportExport $export) {
            $sheets = $export->sheets();
            $districts = $sheets[1];
            $this->assertContains('Value of water lost (GH¢, indicative)', $districts->headings());
            $amasaman = collect($districts->array())->firstWhere(0, 'Amasaman District');
            $this->assertIsString($amasaman[0]);
            $this->assertSame('OK', $amasaman[1]);
            $this->assertSame(100.0, $amasaman[2]);
            $this->assertSame(70.0, $amasaman[5]);

            return true;
        });

        $audit = AuditLog::query()->where('action', 'commercial.export_nrw_xlsx')->sole();
        $this->assertSame(4, $audit->metadata['districts']);
        $this->assertStringNotContainsString('Amasaman', json_encode($audit->toArray()), 'counts only');

        $this->actingAs($rcom)->get(route('commercial.export.nrw', ['format' => 'pdf', 'month' => '2026-07']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        config(['gwl.nrw_export_max_rows' => 3]);
        $this->actingAs($rcom)->get(route('commercial.export.nrw', ['format' => 'xlsx', 'month' => '2026-07']))->assertRedirect()->assertSessionHas('error');

        // export AND view_nrw: a district manager has view_nrw but not export.
        config(['gwl.nrw_export_max_rows' => 2000]);
        $this->actingAs($this->districtManager('DM001', $this->amasaman))->get(route('commercial.export.nrw', ['format' => 'xlsx', 'month' => '2026-07']))->assertForbidden();
    }

    public function test_the_distribution_export_has_no_money_and_is_audited(): void
    {
        Excel::fake();
        $this->actingAs($this->distOfficer())->get(route('distribution.export.nrw', ['month' => '2026-07']))->assertOk();

        Excel::assertDownloaded('nrw-volumes-accra-west-2026-07.xlsx', function (TitledReportExport $export) {
            $all = json_encode(array_map(fn ($sheet) => [$sheet->headings(), $sheet->array()], $export->sheets()));
            $this->assertStringNotContainsString('GH', $all);
            $this->assertStringNotContainsString('Value of water lost', $all);
            $this->assertStringNotContainsString('Estimated', $all);
            $this->assertStringNotContainsString('Customer 1000', $all);

            return true;
        });

        $this->assertSame(1, AuditLog::query()->where('action', 'distribution.export_nrw')->count());
        $this->actingAs($this->person('DM003', $this->amasaman, ['employee', 'district_manager']))->get(route('distribution.export.nrw', ['month' => '2026-07']))->assertForbidden();
    }

    public function test_the_payload_changes_when_either_books_version_changes(): void
    {
        $rcom = $this->rcom();
        $first = $this->rowOf($this->nrw()->report($rcom, NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->amasaman);
        $this->assertSame('100.000', $first['supplied_m3']);

        // A SIV edit (Distribution books) is seen at once.
        $reading = \App\Models\DistSivReading::query()->where('district_id', $this->amasaman->id)->sole();
        app(SivService::class)->update($this->distOfficer(), $reading->id, ['final_volume' => '1200', 'initial_volume' => '1000'], 1);
        $this->assertSame('200.000', $this->rowOf($this->nrw()->report($rcom, NrwService::REACH_COMMERCIAL, null, '2026-07'), $this->amasaman)['supplied_m3']);

        // A billing void (Commercial books) is seen at once: July has no billing any more.
        $upload = \App\Models\ComUpload::query()->live()->sole();
        $this->uploads()->void($rcom, $upload->id, 'Wrong file');
        $report = $this->nrw()->report($rcom, NrwService::REACH_COMMERCIAL, null, '2026-07');
        $this->assertSame(NrwService::NO_BILLING, $this->rowOf($report, $this->amasaman)['status']);
    }

    public function test_the_overview_says_what_to_look_at(): void
    {
        $items = $this->nrw()->insights($this->rcom(), '2026-07');
        $texts = array_column($items, 'text');

        $this->assertContains('NRW in Amasaman District is 70.0% this month, the highest of the region (indicative).', $texts);
        $this->assertContains('Odorkor has no supply entered for July 2026.', $texts);

        Livewire::actingAs($this->rcom())->test(Overview::class)->assertSee('Odorkor has no supply entered for July 2026.');
        // Without commercial.view_nrw: nothing.
        $this->assertSame([], $this->nrw()->insights($this->holder('VIEW01', $this->regionalOffice, ['commercial.view']), '2026-07'));
    }

    public function test_navigation_and_grants(): void
    {
        $navigation = app(ErpNavigation::class);
        $labels = fn ($user, $module) => collect($navigation->build($user, $module)['sidebar'])->pluck('label')->all();

        $this->assertContains('Non-revenue water', $labels($this->rcom(), 'commercial'));
        $this->assertContains('Non-revenue water', $labels($this->distOfficer(), 'distribution'));
        $this->assertNotContains('Non-revenue water', $labels($this->holder('VIEW02', $this->regionalOffice, ['commercial.view']), 'commercial'));

        $holds = fn (string $role, string $permission) => Role::query()->where('name', $role)->firstOrFail()->permissions()->where('name', $permission)->exists();

        foreach (['super_admin', 'regional_commercial_manager', 'commercial_officer', 'district_manager'] as $role) {
            $this->assertTrue($holds($role, 'commercial.view_nrw'), $role);
        }

        foreach (['super_admin', 'distribution_officer', 'district_manager'] as $role) {
            $this->assertTrue($holds($role, 'distribution.view_nrw'), $role);
        }

        $this->assertFalse($holds('distribution_officer', 'commercial.view_nrw'));
        $this->assertFalse($holds('regional_commercial_manager', 'distribution.view_nrw'));
        $this->assertSame('commercial', Permission::query()->where('name', 'commercial.view_nrw')->value('module'));
        $this->assertSame('distribution', Permission::query()->where('name', 'distribution.view_nrw')->value('module'));
    }

    public function test_the_migration_grants_the_same_as_the_seeders(): void
    {
        DB::table('role_permissions')->whereIn('permission_id', Permission::query()->whereIn('name', ['commercial.view_nrw', 'distribution.view_nrw'])->pluck('id'))->delete();

        $migration = require database_path('migrations/2026_11_29_000002_seed_nrw_permissions.php');
        $migration->up();
        $migration->up(); // idempotent

        foreach ($migration::GRANTS as $permission => $roles) {
            $this->assertEqualsCanonicalizing($roles, Role::query()->whereHas('permissions', fn ($q) => $q->where('name', $permission))->pluck('name')->all(), $permission);
        }
    }

    public function test_with_the_other_module_off_the_screen_says_so_and_shows_nothing_else(): void
    {
        config(['gwl.distribution_module_enabled' => false]);

        Livewire::actingAs($this->rcom())->test(CommercialNrw::class)
            ->assertOk()
            ->assertSee('The Distribution module is switched off')
            ->assertDontSee('Amasaman District');
        $this->assertSame([], $this->nrw()->insights($this->rcom(), '2026-07'));
        $this->assertNotContains('Non-revenue water', collect(app(ErpNavigation::class)->build($this->rcom(), 'commercial')['sidebar'])->pluck('label')->all());

        config(['gwl.distribution_module_enabled' => true, 'gwl.commercial_module_enabled' => false]);
        Livewire::actingAs($this->distOfficer())->test(DistributionNrw::class)
            ->assertOk()
            ->assertSee('The Commercial module is switched off')
            ->assertDontSee('Amasaman District');
    }

    #[DataProvider('flags')]
    public function test_with_either_flag_off_no_nrw_route_exists(string $env, array $gone, array $kept): void
    {
        $this->assertTrue(Route::has('commercial.nrw') && Route::has('distribution.nrw'), 'sanity: both on in the tests');

        $this->rebuild($env, 'false');

        try {
            foreach ($gone as $name) {
                $this->assertFalse(Route::has($name), $name);
            }

            foreach ($kept as $name) {
                $this->assertTrue(Route::has($name), $name);
            }
        } finally {
            $this->rebuild($env, 'true', refresh: false);
        }
    }

    public static function flags(): array
    {
        return [
            'distribution off' => ['GWL_DISTRIBUTION_MODULE_ENABLED', ['commercial.nrw', 'commercial.export.nrw', 'distribution.nrw', 'distribution.export.nrw'], ['commercial.home']],
            'commercial off' => ['GWL_COMMERCIAL_MODULE_ENABLED', ['commercial.nrw', 'commercial.export.nrw', 'distribution.nrw', 'distribution.export.nrw'], ['distribution.home']],
        ];
    }

    private function rebuild(string $env, string $value, bool $refresh = true): void
    {
        $_ENV[$env] = $value;
        $_SERVER[$env] = $value;
        putenv($env.'='.$value);

        if ($refresh) {
            $this->refreshApplication();
        }
    }
}
