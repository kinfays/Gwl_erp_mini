<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Non-revenue water (docs/23-module-commercial.md section 13, docs/22-module-distribution.md section 12): two read-only
 * permissions, one per module, and their grants. No table: NRW is computed (Services/Commercial/NrwService), never stored.
 *  - `commercial.view_nrw`: the Commercial NRW screen (same reach as commercial.view); RCOM, Commercial Officer, district
 *    manager and super_admin. Money on it also needs commercial.view.
 *  - `distribution.view_nrw`: the Distribution NRW view (volumes only); the roles that already read SIV.
 * Every role here already has the module, so no module_access row is added. Idempotent. CommercialRolePermissionSeeder and
 * DistributionRolePermissionSeeder repeat the grants for fresh installs and tests.
 */
return new class extends Migration
{
    public const PERMISSIONS = [
        'commercial.view_nrw' => [Permission::MODULE_COMMERCIAL, 'View NRW', 'View non-revenue water (indicative) for the districts the user reaches in Commercial'],
        'distribution.view_nrw' => [Permission::MODULE_DISTRIBUTION, 'View NRW', 'View non-revenue water volumes (indicative) for the districts the user reaches in Distribution'],
    ];

    public const GRANTS = [
        'commercial.view_nrw' => ['super_admin', 'regional_commercial_manager', 'commercial_officer', 'district_manager'],
        'distribution.view_nrw' => ['super_admin', 'distribution_officer', 'district_manager'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name => [$module, $label, $description]) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['display_name' => $label, 'module' => $module, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        foreach (self::GRANTS as $permission => $roles) {
            $permissionId = DB::table('permissions')->where('name', $permission)->value('id');

            foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
