<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agent platform (docs/24-agent-platform.md): two permissions and their grants. Idempotent.
 *  - `agent.manage`: the central Assistant settings page and its switches. super_admin ONLY. Stored with module `uac` so it
 *    is a governed permission (Services/Uac/RoleGrantPolicy::GOVERNED_MODULES): nobody who does not hold it can add it to a
 *    role, so Global Admin (`admin`) cannot give it to anyone. Its slug does not start with `uac.`, so the CheckPermission
 *    shortcut for `admin` does not let Global Admin through either.
 *  - `commercial.use_agent`: the Commercial assistant, for the Commercial roles and district_manager (same reach as
 *    commercial.view: the assistant only ever reads what CommercialScope lets the person read).
 * Every role here already has its module, so no module_access row is added. AgentRolePermissionSeeder and
 * CommercialRolePermissionSeeder repeat the grants for fresh installs and tests.
 */
return new class extends Migration
{
    public const PERMISSIONS = [
        'agent.manage' => [Permission::MODULE_UAC, 'Manage Assistants', 'Switch the assistants on and off, everywhere or per module (super_admin only)'],
        'commercial.use_agent' => [Permission::MODULE_COMMERCIAL, 'Use Assistant', 'Ask the Commercial assistant about the figures the user can already read'],
    ];

    public const GRANTS = [
        'agent.manage' => ['super_admin'],
        'commercial.use_agent' => ['super_admin', 'regional_commercial_manager', 'commercial_officer', 'district_manager'],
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
