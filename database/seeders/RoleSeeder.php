<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class RoleSeeder extends Seeder
{
    /**
     * Roles the ICT team may assign (Role::$ict_assignable), always within their own location scope. Everything
     * else — admin, super_admin, managing_director, ict_team — is Global Admin / super_admin only.
     * The same list is applied to existing databases by migration 2026_09_30_000001.
     */
    public const ICT_ASSIGNABLE = [
        'employee',
        'manager',
        'departmental_manager',
        'district_manager',
        'chief_manager',
        'regional_chief_manager',
        'hr_region',
        'hr_headoffice',
        'secretary',
        'receptionist',
        'transport_manager',
        'driver',
        'g_water',
        'finance_officer',
        'audit_officer',
        'finance_manager',
        'audit_manager',
        'distribution_officer',
        'regional_commercial_manager',
        'commercial_officer',
    ];

    /** Roles whose definition only a super_admin may change and that can never be deleted (Role::$is_protected). */
    public const PROTECTED = ['super_admin', 'admin'];

    public function run(): void
    {
        $roles = [
            'super_admin',
            'admin',
            'hr_headoffice',
            'manager',
            'departmental_manager',
            'hr_region',
            'district_manager',
            'chief_manager',
            'regional_chief_manager',
            'managing_director',
            'employee',
            'ict_team',
            'ict_manager',
            'transport_manager',
            'driver',
            'hs_officer',
            'hs_manager',
            'pr_officer',
            'g_water',
            'finance_officer',
            'audit_officer',
            'finance_manager',
            'audit_manager',
            'distribution_officer',
            'regional_commercial_manager',
            'commercial_officer',
            'secretary',
            'receptionist',
        ];

        foreach ($roles as $role) {
            $displayName = match ($role) {
                'admin' => 'Global Admin',
                'ict_team' => 'ICT Team',
                'ict_manager' => 'ICT Manager',
                'transport_manager' => 'Transport Manager',
                'hs_officer' => 'Health & Safety Officer',
                'hs_manager' => 'Health & Safety Manager',
                'pr_officer' => 'Public Relations Officer',
                'g_water' => 'G-Water',
                'finance_officer' => 'Finance Officer',
                'audit_officer' => 'Audit Officer',
                'finance_manager' => 'Finance Manager',
                'audit_manager' => 'Audit Manager',
                'distribution_officer' => 'Distribution Officer',
                'regional_commercial_manager' => 'Regional Commercial Manager',
                'commercial_officer' => 'Commercial Officer',
                default => Str::of($role)->replace('_', ' ')->title()->toString(),
            };

            Role::query()->updateOrCreate(
                ['name' => $role],
                [
                    'display_name' => $displayName,
                    'description' => $displayName.' system role',
                    // G-Water is a role the roles screen may edit (design section 6); the rest are system roles.
                    'is_system' => ! in_array($role, ['g_water', 'finance_officer', 'audit_officer', 'finance_manager', 'audit_manager', 'distribution_officer', 'regional_commercial_manager', 'commercial_officer'], true),
                    'ict_assignable' => in_array($role, self::ICT_ASSIGNABLE, true),
                    'is_protected' => in_array($role, self::PROTECTED, true),
                ]
            );
        }
    }
}
