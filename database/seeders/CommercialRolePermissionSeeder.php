<?php

namespace Database\Seeders;

use App\Models\ModuleAccess;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Mirrors the grants of migration 2026_11_28_000003_seed_commercial_access, for fresh installs (the migration runs before
 * RoleSeeder there) and for tests that seed roles themselves (docs/23-module-commercial.md):
 *  - super_admin and regional_commercial_manager: every commercial.* permission and the module;
 *  - commercial_officer: view, view_customers, upload, export (what they may do depends on where they are based: CommercialScope);
 *  - district_manager: view and view_customers, read-only, their own district.
 *  - commercial.view_nrw (migration 2026_11_29_000002_seed_nrw_permissions): all four roles, read-only.
 *  - commercial.use_agent (migration 2026_12_06_000002_seed_agent_permissions): all four roles; the assistant reads only
 *    what CommercialScope already lets the person read (docs/24-agent-platform.md).
 *  - commercial.view_customer_details (migration 2026_12_06_000004_seed_customer_details_permission): all four roles; full
 *    debtor names and account numbers in assistant report files (masked otherwise).
 * Nobody else holds any.
 */
class CommercialRolePermissionSeeder extends Seeder
{
    public const GRANTS = [
        'super_admin' => ['commercial.view', 'commercial.view_customers', 'commercial.upload', 'commercial.manage_targets', 'commercial.export', 'commercial.view_nrw', 'commercial.use_agent', 'commercial.view_customer_details'],
        'regional_commercial_manager' => ['commercial.view', 'commercial.view_customers', 'commercial.upload', 'commercial.manage_targets', 'commercial.export', 'commercial.view_nrw', 'commercial.use_agent', 'commercial.view_customer_details'],
        'commercial_officer' => ['commercial.view', 'commercial.view_customers', 'commercial.upload', 'commercial.export', 'commercial.view_nrw', 'commercial.use_agent', 'commercial.view_customer_details'],
        'district_manager' => ['commercial.view', 'commercial.view_customers', 'commercial.view_nrw', 'commercial.use_agent', 'commercial.view_customer_details'],
    ];

    public function run(): void
    {
        foreach (self::GRANTS as $roleName => $slugs) {
            $role = Role::query()->where('name', $roleName)->first();

            if (! $role) {
                continue;
            }

            $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('name', $slugs)->pluck('id')->all());

            ModuleAccess::query()->updateOrCreate(
                ['role_id' => $role->id, 'module' => Permission::MODULE_COMMERCIAL],
                ['can_access' => true]
            );
        }
    }
}
