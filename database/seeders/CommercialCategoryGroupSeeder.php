<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mirrors the category groups seeded by migration 2026_11_28_000005_group_commercial_categories_and_total_payments
 * (docs/23-module-commercial.md): PRIVATE, MDAs and OTHERS of the company's "Revenue Summary Report By Category - With
 * Grouping". Only adds a code that is missing, so it never undoes a regrouping made on the Category groups screen. Read the
 * groups only through App\Services\Commercial\CategoryGroups.
 */
class CommercialCategoryGroupSeeder extends Seeder
{
    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> code, name, segment, confirmed (keep equal to the migration) */
    public const GROUPS = [
        ['601', 'Bulk Water Sales', 'private', true],
        ['602', 'Bulk Supply Free Zones', 'others', false],
        ['605', 'Tanker Service', 'private', true],
        ['609', 'Non Residential', 'private', true],
        ['610', 'Commercial Water Sale', 'private', true],
        ['611', 'Domestic Metered', 'private', true],
        ['612', 'Commercial', 'private', true],
        ['613', 'Industrial', 'private', true],
        ['614', 'Private Institution', 'private', true],
        ['615', 'Sachet Water', 'private', true],
        ['616', 'Domestic Sewer', 'others', false],
        ['617', 'Commercial Sewer', 'others', false],
        ['618', 'Industrial Sewer', 'private', true],
        ['619', 'Institution Sewer', 'others', false],
        ['620', 'Security Services', 'mda', true],
        ['621', 'Ministries\\Departments\\Agencies', 'mda', true],
        ['622', 'Metropolitan\\Municipal\\District Assemblies', 'mda', true],
        ['623', '1st Cycle Institution', 'mda', true],
        ['624', '2nd Cycle Institution', 'mda', true],
        ['625', 'Municipal Sewer', 'others', false],
        ['626', 'Government Sewer', 'others', false],
        ['627', 'Post & Telcom', 'private', true],
        ['628', 'Broadcasting', 'others', false],
        ['629', '3rd Cycle Institution', 'mda', true],
        ['630', 'Bottled Water and Drinks', 'private', true],
        ['631', 'Intra Comp Sales', 'private', true],
        ['632', 'Ports and Harbours', 'others', false],
        ['633', 'Bottled Water and Drinks Sewer', 'others', false],
        ['635', 'Tanker Owners', 'private', true],
        ['641', 'Standpipes', 'others', false],
        ['642', 'Hand Pumps', 'others', false],
        ['643', 'Metered Standpipes', 'private', true],
        ['651', 'Reconnection Fee', 'others', true],
        ['652', 'New Service Connection Fee', 'others', true],
        ['653', 'Meter Rent Charges', 'others', false],
        ['654', 'Transport Charges', 'others', true],
        ['662', 'Rental From G. House', 'others', true],
        ['672', 'Transport Hire', 'others', true],
        ['674', 'Other Revenue', 'others', true],
        ['999', 'Unknown', 'others', true],
    ];

    public function run(): void
    {
        if (! Schema::hasTable('com_category_groups')) {
            return;
        }

        foreach (self::GROUPS as $i => [$code, $name, $segment, $confirmed]) {
            if (! DB::table('com_category_groups')->where('code', $code)->exists()) {
                DB::table('com_category_groups')->insert([
                    'code' => $code, 'name' => $name, 'segment' => $segment, 'sort_order' => ($i + 1) * 10,
                    'confirmed' => $confirmed, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}
