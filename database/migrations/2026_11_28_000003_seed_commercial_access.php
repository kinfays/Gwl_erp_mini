<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial (docs/23-module-commercial.md): the five commercial.* permissions, the two roles `regional_commercial_manager`
 * (RCOM, regional office only) and `commercial_officer` (regional office or district; what they may do depends on where they
 * are based, CommercialScope), and module_access + grants. `district_manager` gets the module read-only. Idempotent.
 * CommercialRolePermissionSeeder repeats the grants for fresh installs (this migration runs before any role exists there) and
 * for tests that seed roles themselves.
 */
return new class extends Migration
{
    public const ROLES = [
        'regional_commercial_manager' => ['Regional Commercial Manager', 'Uploads the monthly billing report, sets the yearly district targets and reads every district of the region'],
        'commercial_officer' => ['Commercial Officer', 'At the regional office uploads the monthly billing report and reads the region; at a district reads that district'],
    ];

    public const PERMISSIONS = [
        'commercial.view' => 'View',
        'commercial.view_customers' => 'View Customers',
        'commercial.upload' => 'Upload Billing Report',
        'commercial.manage_targets' => 'Manage Targets',
        'commercial.export' => 'Export',
    ];

    public const GRANTS = [
        'super_admin' => ['commercial.view', 'commercial.view_customers', 'commercial.upload', 'commercial.manage_targets', 'commercial.export'],
        'regional_commercial_manager' => ['commercial.view', 'commercial.view_customers', 'commercial.upload', 'commercial.manage_targets', 'commercial.export'],
        'commercial_officer' => ['commercial.view', 'commercial.view_customers', 'commercial.upload'],
        'district_manager' => ['commercial.view', 'commercial.view_customers'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::ROLES as $name => [$display, $description]) {
            $role = ['display_name' => $display, 'description' => $description, 'is_system' => false, 'created_at' => $now, 'updated_at' => $now];

            foreach (['ict_assignable' => true, 'is_protected' => false] as $column => $value) {
                if (Schema::hasColumn('roles', $column)) {
                    $role[$column] = $value;
                }
            }

            if (! DB::table('roles')->where('name', $name)->exists()) {
                DB::table('roles')->insert(['name' => $name] + $role);
            }
        }

        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                [
                    'display_name' => $label,
                    'module' => Permission::MODULE_COMMERCIAL,
                    'description' => $label.' permission for COMMERCIAL module',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        foreach (self::GRANTS as $roleName => $slugs) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');

            if (! $roleId) {
                continue;
            }

            DB::table('module_access')->updateOrInsert(
                ['role_id' => $roleId, 'module' => Permission::MODULE_COMMERCIAL],
                ['can_access' => true, 'created_at' => $now, 'updated_at' => $now]
            );

            foreach (DB::table('permissions')->whereIn('name', $slugs)->pluck('id') as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        DB::table('module_access')->where('module', Permission::MODULE_COMMERCIAL)->delete();

        $roleIds = DB::table('roles')->whereIn('name', array_keys(self::ROLES))->pluck('id');
        DB::table('user_roles')->whereIn('role_id', $roleIds)->delete();
        DB::table('role_permissions')->whereIn('role_id', $roleIds)->delete();
        DB::table('roles')->whereIn('id', $roleIds)->delete();
    }
};
