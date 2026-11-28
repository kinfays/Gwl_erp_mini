<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Distribution (docs/22-module-distribution.md): the four distribution.* permissions, the `distribution_officer` role (display
 * name "Distribution Officer", ICT may assign it, not protected, not a system role; a REGIONAL role, so RoleGrantPolicy refuses
 * it to Head Office staff), and module_access + grants for that role and super_admin. Idempotent. No supply points or readings
 * are seeded here (Database\Seeders\DistributionDemoSeeder makes local demo data). DistributionRolePermissionSeeder repeats
 * the grants for fresh installs (this migration runs before any role exists there) and for tests that seed roles themselves.
 */
return new class extends Migration
{
    public const ROLE = 'distribution_officer';

    public const PERMISSIONS = [
        'distribution.view' => 'View',
        'distribution.record_siv' => 'Record Supply Input Volumes',
        'distribution.manage_supply_points' => 'Manage Supply Points',
        'distribution.export' => 'Export',
    ];

    public function up(): void
    {
        $now = now();

        $role = [
            'display_name' => 'Distribution Officer',
            'description' => 'Records the monthly supply input volumes of the regional office',
            'is_system' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        foreach (['ict_assignable' => true, 'is_protected' => false] as $column => $value) {
            if (Schema::hasColumn('roles', $column)) {
                $role[$column] = $value;
            }
        }

        if (! DB::table('roles')->where('name', self::ROLE)->exists()) {
            DB::table('roles')->insert(['name' => self::ROLE] + $role);
        }

        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                [
                    'display_name' => $label,
                    'module' => Permission::MODULE_DISTRIBUTION,
                    'description' => $label.' permission for DISTRIBUTION module',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        $permissionIds = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');

        foreach (DB::table('roles')->whereIn('name', [self::ROLE, 'super_admin'])->pluck('id') as $roleId) {
            DB::table('module_access')->updateOrInsert(
                ['role_id' => $roleId, 'module' => Permission::MODULE_DISTRIBUTION],
                ['can_access' => true, 'created_at' => $now, 'updated_at' => $now]
            );

            foreach ($permissionIds as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->where('module', Permission::MODULE_DISTRIBUTION)->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('module_access')->where('module', Permission::MODULE_DISTRIBUTION)->delete();
        DB::table('permissions')->where('module', Permission::MODULE_DISTRIBUTION)->delete();

        $roleId = DB::table('roles')->where('name', self::ROLE)->value('id');

        if ($roleId) {
            DB::table('user_roles')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }
    }
};
