<?php

namespace Database\Seeders;

use App\Models\ModuleAccess;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Mirrors the grants of migrations 2026_11_27_000005_seed_distribution_access and 2026_11_28_000001_rework_distribution_per_district,
 * for fresh installs (the migrations run before RoleSeeder there) and for tests that seed roles themselves:
 *  - distribution_officer and super_admin: every distribution.* permission and the module;
 *  - district_manager: distribution.view and the module (read-only, their own district: DistributionScope).
 *  - distribution.view_nrw (migration 2026_11_29_000002_seed_nrw_permissions): all three, read-only, volumes only.
 * Nobody else holds any.
 */
class DistributionRolePermissionSeeder extends Seeder
{
    public const GRANTS = [
        'distribution_officer' => ['distribution.view', 'distribution.record_siv', 'distribution.export', 'distribution.view_nrw'],
        'super_admin' => ['distribution.view', 'distribution.record_siv', 'distribution.export', 'distribution.view_nrw'],
        'district_manager' => ['distribution.view', 'distribution.view_nrw'],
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
                ['role_id' => $role->id, 'module' => Permission::MODULE_DISTRIBUTION],
                ['can_access' => true]
            );
        }
    }
}
