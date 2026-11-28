<?php

namespace Database\Seeders;

use App\Models\ModuleAccess;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class ModuleAccessSeeder extends Seeder
{
    public function run(): void
    {
        $hrModules = array_values(array_filter(
            Permission::MODULES,
            fn (string $module) => ! in_array($module, [
                Permission::MODULE_UAC,
                Permission::MODULE_ASSETS,
                Permission::MODULE_TRANSPORT,
                Permission::MODULE_GWATER,
                Permission::MODULE_FINANCE,
                Permission::MODULE_AUDIT,
                Permission::MODULE_DISTRIBUTION,
                Permission::MODULE_COMMERCIAL,
            ], true)
        ));

        $accessMap = [
            'super_admin' => Permission::MODULES,
            // Assets access lets admin reach the MDM screens (their routes are the only Assets routes that list admin).
            'admin' => [Permission::MODULE_UAC, Permission::MODULE_ASSETS],
            'ict_team' => [Permission::MODULE_UAC, Permission::MODULE_ASSETS],
            'ict_manager' => [Permission::MODULE_UAC, Permission::MODULE_ASSETS],
            'transport_manager' => [Permission::MODULE_TRANSPORT],
            'driver' => [Permission::MODULE_TRANSPORT],
            'hs_officer' => [],
            'hs_manager' => [],
            'pr_officer' => [],
            'g_water' => [Permission::MODULE_GWATER],
            'finance_officer' => [Permission::MODULE_FINANCE],
            'audit_officer' => [Permission::MODULE_AUDIT],
            'finance_manager' => [Permission::MODULE_FINANCE],
            'audit_manager' => [Permission::MODULE_AUDIT],
            'distribution_officer' => [Permission::MODULE_DISTRIBUTION],
            'regional_commercial_manager' => [Permission::MODULE_COMMERCIAL],
            'commercial_officer' => [Permission::MODULE_COMMERCIAL],
            'hr_headoffice' => $hrModules,
            'hr_region' => $hrModules,
            'secretary' => [Permission::MODULE_LETTERS],
            'manager' => [Permission::MODULE_LEAVE, Permission::MODULE_STAFF, Permission::MODULE_LETTERS],
            'departmental_manager' => [Permission::MODULE_LEAVE, Permission::MODULE_STAFF, Permission::MODULE_LETTERS],
            // Distribution and Commercial: read-only, their own district (DistributionScope, CommercialScope).
            'district_manager' => [Permission::MODULE_LEAVE, Permission::MODULE_STAFF, Permission::MODULE_LETTERS, Permission::MODULE_DISTRIBUTION, Permission::MODULE_COMMERCIAL],
            'chief_manager' => [Permission::MODULE_LEAVE, Permission::MODULE_STAFF, Permission::MODULE_LETTERS],
            'regional_chief_manager' => [Permission::MODULE_LEAVE, Permission::MODULE_STAFF, Permission::MODULE_LETTERS],
            'managing_director' => [Permission::MODULE_LEAVE],
            'employee' => [Permission::MODULE_LEAVE, Permission::MODULE_TRANSPORT],
            'receptionist' => [Permission::MODULE_VISITORS],
        ];

        foreach ($accessMap as $roleSlug => $modules) {
            // Every member of staff reports incidents, so every role may enter Health & Safety; its permissions decide what
            // they then see.
            $modules[] = Permission::MODULE_HEALTH_SAFETY;

            // Likewise every member of staff reads the blog of their own region; only blog.manage_posts (PR Officer) writes.
            $modules[] = Permission::MODULE_BLOG;

            $role = Role::query()->where('name', $roleSlug)->first();

            if (! $role) {
                continue;
            }

            foreach (Permission::MODULES as $module) {
                ModuleAccess::query()->updateOrCreate(
                    [
                        'role_id' => $role->id,
                        'module' => $module,
                    ],
                    [
                        'can_access' => in_array($module, $modules, true),
                    ]
                );
            }
        }
    }
}
