<?php

namespace Tests\Feature\Distribution;

use App\Models\District;
use App\Models\DistSivReading;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Distribution\DistributionScope;
use App\Services\Distribution\SivService;
use Database\Seeders\DistributionRolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Transport\TransportTestCase;

/**
 * Fixtures for the Distribution tests. Reuses the Transport ones (Accra West with Sowutuom, Odorkor and Head Office, which
 * SHARES Accra West's region id; Ashanti with Kumasi; people in a place), adds Amasaman and the Accra West Regional Office to
 * Accra West, and seeds the Distribution grants. The clock is fixed at 27 November 2026, so November 2026 is the current month.
 */
abstract class DistributionTestCase extends TransportTestCase
{
    /** The officer's Amasaman sheet: [month, initial, final, supplied]. */
    public const AMASAMAN = [
        ['2026-07', '3692194.07', '3747241.44', '55047.370'],
        ['2026-08', '3747241.44', '3804929.72', '57688.280'],
        ['2026-09', '3804929.72', '3874954.22', '70024.500'],
        ['2026-10', '3874954.22', '3936523.852', '61569.632'],
    ];

    protected District $amasaman;

    protected District $regionalOffice;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-27 09:00:00');
        $this->seed(DistributionRolePermissionSeeder::class);

        $this->amasaman = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Amasaman District']);
        $this->regionalOffice = District::query()->create(['region_id' => $this->accraWest->id, 'district_name' => 'Accra West Regional Office']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function siv(): SivService
    {
        return app(SivService::class);
    }

    protected function scope(): DistributionScope
    {
        return app(DistributionScope::class);
    }

    /** A Distribution Officer, based at the Accra West Regional Office unless told otherwise. */
    protected function officer(string $staffId = 'DO001', ?District $district = null): User
    {
        return $this->person($staffId, $district ?? $this->regionalOffice, ['employee', 'distribution_officer']);
    }

    /** A District Manager based in the district. */
    protected function districtManager(string $staffId, District $district): User
    {
        return $this->person($staffId, $district, ['employee', 'district_manager']);
    }

    /** A user whose only extra role carries just these distribution permissions (and the module). */
    protected function holder(string $staffId, District $district, array $permissions): User
    {
        $role = Role::query()->create(['name' => 'dist_'.strtolower($staffId), 'display_name' => 'Dist '.$staffId, 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        DB::table('module_access')->updateOrInsert(['role_id' => $role->id, 'module' => Permission::MODULE_DISTRIBUTION], ['can_access' => true]);

        return $this->person($staffId, $district, ['employee', $role->name]);
    }

    /**
     * Records the officer's Amasaman months (all four by default) for the district, as the user.
     *
     * @return list<DistSivReading>
     */
    protected function recordAmasaman(User $user, ?District $district = null, int $months = 4): array
    {
        $this->actingAs($user);
        $readings = [];

        foreach (array_slice(self::AMASAMAN, 0, $months) as $i => [$month, $initial, $final]) {
            $readings[] = $this->siv()->record($user, ($district ?? $this->amasaman)->id, [
                'period_month' => $month,
                'initial_volume' => $i === 0 ? $initial : null,
                'final_volume' => $final,
            ]);
        }

        return $readings;
    }
}
