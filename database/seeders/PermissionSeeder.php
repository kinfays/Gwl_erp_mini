<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'leave' => [
                'leave.view_own',
                'leave.apply',
                'leave.view_zone',
                'leave.approve_recommend',
                'leave.approve_final',
                'leave.manage_compulsory',
                'leave.export',
                'leave.delete_own',
                'leave.manage_hr_contacts',
                'leave.sign_letters',
                'leave.manage_letter_settings',
                'leave.manage_acting',
            ],
            'staff' => [
                'staff.view',
                'staff.create',
                'staff.edit',
                'staff.deactivate',
                'staff.import',
                'staff.export',
                'staff.view_reports',
                'staff.manage_departments',
                'staff.manage_regions',
                'staff.manage_locations',
                'staff.manage_job_titles',
            ],
            'letters' => [
                'letters.view',
                'letters.create',
                'letters.forward',
                'letters.remark',
                'letters.close',
                'letters.export',
            ],
            'visitors' => [
                'visitors.kiosk',
                'visitors.receptionist_view',
                'visitors.checkout',
                'visitors.export',
            ],
            'uac' => [
                'uac.view_users',
                'uac.create_users',
                'uac.edit_users',
                'uac.assign_roles',
                'uac.manage_roles',
                'uac.manage_permissions',
                'uac.import_data',
                'uac.view_audit_log',
                // Agent platform (docs/24-agent-platform.md): the central Assistant settings page, super_admin only. Kept under
                // `uac` on purpose: a governed module, so only a holder can grant it (RoleGrantPolicy).
                'agent.manage',
            ],
            'assets' => [
                'assets.view_dashboard',
                'assets.view_inventory',
                'assets.create',
                'assets.edit',
                'assets.manage_models',
                'assets.manage_manufacturers',
                'assets.manage_maintenance',
                'assets.manage_reports',
                'assets.view_agent_reports',
                'assets.link_agent_reports',
                'assets.agent_ingest',
                'assets.manage_ip_ranges',
                'assets.manage_replacement_policy',
                'assets.manage_issue_categories',
                'assets.manage_audits',
                'assets.export_audits',
                'assets.export_inventory',
                'assets.export_reports',
                'assets.export_maintenance',
                'assets.import',
                'assets.delete',
                'assets.view_racks',
                'assets.manage_racks',
                'assets.view_network_secrets',
                'assets.mdm_view',
                'assets.mdm_manage_policies',
                'assets.mdm_enroll',
                'assets.mdm_command',
                'assets.mdm_wipe',
            ],
            'transport' => [
                'transport.view_dashboard',
                'transport.view_vehicles',
                'transport.create_vehicles',
                'transport.edit_vehicles',
                'transport.assign_vehicles',
                'transport.import_vehicles',
                'transport.view_own_vehicle',
                'transport.log_mileage',
                'transport.report_issues',
                'transport.manage_issues',
                'transport.manage_maintenance',
                'transport.manage_expenses',
                'transport.export_expenses',
                'transport.view_reports',
                'transport.renew_documents',
                'transport.manage_vehicle_catalog',
            ],
            'health_safety' => [
                'health_safety.report_incident',
                'health_safety.view_incidents',
                'health_safety.view_injury_details',
                'health_safety.manage_incidents',
                'health_safety.approve_closure',
                'health_safety.record_on_behalf',
                'health_safety.view_dashboard',
                'health_safety.view_equipment',
                'health_safety.record_checks',
                'health_safety.manage_equipment',
                'health_safety.manage_ppe',
                'health_safety.manage_master_data',
                'health_safety.export_reports',
                'health_safety.manage_settings',
            ],
            'blog' => [
                'blog.manage_posts',
            ],
            'gwater' => [
                'gwater.view',
                'gwater.record',
                'gwater.manage_prices',
                'gwater.view_reports',
                'gwater.void',
                'gwater.reimburse',
                'gwater.export',
            ],
            'finance' => [
                'finance.view',
                'finance.create_pv',
                'finance.void_pv',
                'finance.acknowledge',
                'finance.manage_categories',
                'finance.manage_suppliers',
                'finance.deactivate_suppliers',
                'finance.import_suppliers',
                'finance.view_reports',
                'finance.export',
                'finance.manage_reminders',
            ],
            'audit' => [
                'audit.view',
                'audit.review',
                'audit.view_reports',
                'audit.export',
                'audit.view_reviewed',
                'audit.manage_reminders',
                'audit.assign',
            ],
            'distribution' => [
                'distribution.view',
                'distribution.record_siv',
                'distribution.export',
                'distribution.view_nrw',
            ],
            'commercial' => [
                'commercial.view',
                'commercial.view_customers',
                'commercial.upload',
                'commercial.manage_targets',
                'commercial.export',
                'commercial.view_nrw',
                'commercial.use_agent',
                'commercial.view_customer_details',
            ],
        ];

        foreach ($permissions as $module => $slugs) {
            foreach ($slugs as $slug) {
                $display = match ($slug) {
                    'staff.view_reports' => 'View Staff Reports',
                    'distribution.record_siv' => 'Record Supply Input Volumes',
                    'commercial.upload' => 'Upload Billing Report',
                    'commercial.view_nrw', 'distribution.view_nrw' => 'View NRW',
                    'agent.manage' => 'Manage Assistants',
                    'commercial.use_agent' => 'Use Assistant',
                    'commercial.view_customer_details' => 'View Customer Details In Reports',
                    default => Str::of($slug)
                        ->after('.')
                        ->replace('_', ' ')
                        ->title()
                        ->toString(),
                };

                Permission::query()->updateOrCreate(
                    ['name' => $slug],
                    [
                        'display_name' => $display,
                        'module' => $module,
                        'description' => $display.' permission for '.strtoupper($module).' module',
                    ]
                );
            }
        }
    }
}
