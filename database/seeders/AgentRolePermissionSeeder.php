<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Mirrors the platform grant of migration 2026_12_06_000002_seed_agent_permissions (docs/24-agent-platform.md): `agent.manage`
 * (the central Assistant settings page) to super_admin ONLY. Global Admin (`admin`) never gets it. The module grants
 * (commercial.use_agent) live in each module's own seeder.
 */
class AgentRolePermissionSeeder extends Seeder
{
    public const GRANTS = [
        'super_admin' => ['agent.manage'],
    ];

    public function run(): void
    {
        foreach (self::GRANTS as $roleName => $slugs) {
            $role = Role::query()->where('name', $roleName)->first();

            if ($role) {
                $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('name', $slugs)->pluck('id')->all());
            }
        }
    }
}
