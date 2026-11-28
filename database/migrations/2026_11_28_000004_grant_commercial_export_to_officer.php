<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Commercial: the Commercial Officer may export (Commercial team's decision, docs/23-module-commercial.md section 3). What
 * they export is still only what they reach (CommercialScope: the region at the regional office, their own district at a
 * district), and customer lists still need commercial.view_customers. Idempotent; CommercialRolePermissionSeeder matches it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('name', 'commercial_officer')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'commercial.export')->value('id');

        if ($roleId && $permissionId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'commercial_officer')->value('id');
        $permissionId = DB::table('permissions')->where('name', 'commercial.export')->value('id');

        if ($roleId && $permissionId) {
            DB::table('role_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        }
    }
};
