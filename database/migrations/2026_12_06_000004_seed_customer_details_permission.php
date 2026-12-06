<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `commercial.view_customer_details` (docs/24-agent-platform.md, Reports; docs/23-module-commercial.md): whether a report file
 * prepared by the Commercial assistant shows a debtor's full name and account number. Without it the file shows initials and
 * the last 4 digits of the account. Granted to super_admin, regional_commercial_manager, commercial_officer and
 * district_manager (a district manager's reach is their own district, so they see the names of their own customers only).
 * The Debtors screen and its export are NOT changed by it (they keep needing commercial.view_customers). Idempotent;
 * CommercialRolePermissionSeeder repeats the grants for fresh installs and tests.
 */
return new class extends Migration
{
    public const NAME = 'commercial.view_customer_details';

    public const ROLES = ['super_admin', 'regional_commercial_manager', 'commercial_officer', 'district_manager'];

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->updateOrInsert(['name' => self::NAME], [
            'display_name' => 'View Customer Details In Reports',
            'module' => Permission::MODULE_COMMERCIAL,
            'description' => 'See debtors\' full names and account numbers in assistant report files (otherwise initials and last 4 digits)',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('permissions')->where('name', self::NAME)->value('id');

        foreach (DB::table('roles')->whereIn('name', self::ROLES)->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', self::NAME)->value('id');

        if ($id) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
