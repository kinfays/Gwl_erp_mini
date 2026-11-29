<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial (docs/23-module-commercial.md): the category groups PRIVATE / MDAs / OTHERS of the company's "Revenue Summary
 * Report By Category - With Grouping", and Collection = Total Payments (Paid This Month + Prev Month Payment + Offset Payment).
 *
 * - `com_category_groups`: one row per service category code (the code is the key, a string). `segment` is private | mda |
 *   others; `confirmed` is false for codes that sit in Others only because nobody has assigned them yet. Read ONLY through
 *   App\Services\Commercial\CategoryGroups; edited only by super_admin. Nothing is deleted, only regrouped.
 * - `com_customer_months`: + `prev_month_payment`, `offset_payment`, `water_charge` (NULL on rows stored before this
 *   migration: the first build did not keep them, so those months are marked "collection excludes prior-month and offset
 *   payments" until the month is uploaded again). `is_private` is dropped: a customer's group is always looked up in
 *   com_category_groups, so it can never go stale.
 * - Facts (`com_route_facts`, `com_category_facts`): + the parts of the payments, `adjusted` (Revenue Adjustment) and
 *   `balance_due` (closing balance, net). `com_category_facts.is_private` becomes `segment`. The route and meter facts of
 *   live uploads are rebuilt from the customer rows by `php artisan commercial:rebuild-facts` (run it after this migration);
 *   the category facts' segment is set here from the new table, so the district figures are right straight away.
 * - `com_uploads.collection_partial`: true when the month's collection lacks prior-month and offset payments.
 *
 * Every column here is a plain number, string or boolean (no new foreign key), so there is no FK width to match.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> code, name, segment, confirmed */
    private const GROUPS = [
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

    public function up(): void
    {
        if (! Schema::hasTable('com_category_groups')) {
            Schema::create('com_category_groups', function (Blueprint $table) {
                $table->string('code', 10)->primary();
                $table->string('name', 120);
                $table->string('segment', 10)->index();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('confirmed')->default(false);
                $table->timestamps();
            });
        }

        $now = now();

        foreach (self::GROUPS as $i => [$code, $name, $segment, $confirmed]) {
            if (! DB::table('com_category_groups')->where('code', $code)->exists()) {
                DB::table('com_category_groups')->insert([
                    'code' => $code, 'name' => $name, 'segment' => $segment, 'sort_order' => ($i + 1) * 10,
                    'confirmed' => $confirmed, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (Schema::hasTable('com_customer_months')) {
            Schema::table('com_customer_months', function (Blueprint $table) {
                if (! Schema::hasColumn('com_customer_months', 'prev_month_payment')) {
                    $table->bigInteger('prev_month_payment')->nullable()->after('paid_this_month');
                }

                if (! Schema::hasColumn('com_customer_months', 'offset_payment')) {
                    $table->bigInteger('offset_payment')->nullable()->after('prev_month_payment');
                }

                if (! Schema::hasColumn('com_customer_months', 'water_charge')) {
                    $table->bigInteger('water_charge')->nullable()->after('consume');
                }
            });

            if (Schema::hasColumn('com_customer_months', 'is_private')) {
                Schema::table('com_customer_months', fn (Blueprint $table) => $table->dropColumn('is_private'));
            }
        }

        foreach (['com_route_facts', 'com_category_facts'] as $facts) {
            if (! Schema::hasTable($facts)) {
                continue;
            }

            Schema::table($facts, function (Blueprint $table) use ($facts) {
                foreach (['paid_this_month', 'prev_month_payment', 'offset_payment', 'adjusted', 'balance_due'] as $column) {
                    if (! Schema::hasColumn($facts, $column)) {
                        $table->bigInteger($column)->default(0);
                    }
                }
            });

            // Before this migration `collection` was Paid This Month only.
            DB::table($facts)->update(['paid_this_month' => DB::raw('collection')]);
        }

        if (Schema::hasTable('com_category_facts')) {
            if (! Schema::hasColumn('com_category_facts', 'segment')) {
                Schema::table('com_category_facts', fn (Blueprint $table) => $table->string('segment', 10)->default('others')->after('service_category'));
            }

            if (Schema::hasColumn('com_category_facts', 'is_private')) {
                Schema::table('com_category_facts', fn (Blueprint $table) => $table->dropColumn('is_private'));
            }

            // Each category fact is one code, so its group is known now (the route and meter facts need the customer rows).
            foreach (['private', 'mda'] as $segment) {
                DB::table('com_category_facts')
                    ->whereIn('service_category', DB::table('com_category_groups')->where('segment', $segment)->select('code'))
                    ->update(['segment' => $segment]);
            }
        }

        if (Schema::hasTable('com_uploads') && ! Schema::hasColumn('com_uploads', 'collection_partial')) {
            Schema::table('com_uploads', fn (Blueprint $table) => $table->boolean('collection_partial')->default(false)->after('warning_count'));

            // Every month read before this migration lacks the prior-month and offset payments.
            DB::table('com_uploads')->whereNotNull('period_month')->update(['collection_partial' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('com_uploads') && Schema::hasColumn('com_uploads', 'collection_partial')) {
            Schema::table('com_uploads', fn (Blueprint $table) => $table->dropColumn('collection_partial'));
        }

        if (Schema::hasTable('com_category_facts')) {
            if (! Schema::hasColumn('com_category_facts', 'is_private')) {
                Schema::table('com_category_facts', fn (Blueprint $table) => $table->boolean('is_private')->default(false));
            }

            if (Schema::hasColumn('com_category_facts', 'segment')) {
                DB::table('com_category_facts')->where('segment', 'private')->update(['is_private' => true]);
                Schema::table('com_category_facts', fn (Blueprint $table) => $table->dropColumn('segment'));
            }
        }

        foreach (['com_route_facts', 'com_category_facts'] as $facts) {
            if (Schema::hasTable($facts)) {
                foreach (['paid_this_month', 'prev_month_payment', 'offset_payment', 'adjusted', 'balance_due'] as $column) {
                    if (Schema::hasColumn($facts, $column)) {
                        Schema::table($facts, fn (Blueprint $table) => $table->dropColumn($column));
                    }
                }
            }
        }

        if (Schema::hasTable('com_customer_months')) {
            if (! Schema::hasColumn('com_customer_months', 'is_private')) {
                Schema::table('com_customer_months', fn (Blueprint $table) => $table->boolean('is_private')->default(false));
                DB::table('com_customer_months')
                    ->whereIn('service_category', DB::table('com_category_groups')->where('segment', 'private')->select('code'))
                    ->update(['is_private' => true]);
            }

            foreach (['prev_month_payment', 'offset_payment', 'water_charge'] as $column) {
                if (Schema::hasColumn('com_customer_months', $column)) {
                    Schema::table('com_customer_months', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }

        Schema::dropIfExists('com_category_groups');
    }
};
