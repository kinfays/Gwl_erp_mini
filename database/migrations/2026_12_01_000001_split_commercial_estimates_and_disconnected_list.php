<?php

use App\Services\Commercial\Vocabulary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial (docs/23-module-commercial.md): the two estimates kept apart, the billing of the billing-quality rows, and the one
 * disconnected list.
 *
 * - The billing system's bill status has two estimates: ESTIMATE = "Estimate (No meter or Faulty Meter)" and ESTIMATED =
 *   "Estimate (System Generated)" (Vocabulary::ESTIMATES). Until now the upload stored ESTIMATED for both, so a month read
 *   before this migration cannot be split from its customer rows: its new split columns stay NULL ("not split, re-upload the
 *   month") and `com_uploads.estimates_split` is false. A month read from now on stores the two apart and is split.
 * - Route and category facts gain `estimate_no_meter_count` / `_billing`, `estimate_system_count` / `_billing` (NULL = not
 *   split), and `unbilled_billing`, `estimated_billing` (both estimates together; known for every month). They are filled by
 *   `php artisan commercial:rebuild-facts` from the customer rows (run it after this migration).
 * - Disconnected is DISC or DISN only (Vocabulary::DISCONNECTED_STATUSES; DISO is not). The stored `is_disconnected` of the
 *   customer rows is worked out again from their stored account status with that one list; the facts' disconnected counts
 *   follow with the rebuild. Rows are only updated here (plain queries, as the service's purges), never deleted.
 *
 * No foreign key is added, so there is no FK width to match.
 */
return new class extends Migration
{
    private const FACT_TABLES = ['com_route_facts', 'com_category_facts'];

    public function up(): void
    {
        foreach (self::FACT_TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                if (! Schema::hasColumn($name, 'unbilled_billing')) {
                    $table->bigInteger('unbilled_billing')->default(0);
                }

                if (! Schema::hasColumn($name, 'estimated_billing')) {
                    $table->bigInteger('estimated_billing')->default(0);
                }

                if (! Schema::hasColumn($name, 'estimate_no_meter_count')) {
                    $table->unsignedInteger('estimate_no_meter_count')->nullable();
                }

                if (! Schema::hasColumn($name, 'estimate_no_meter_billing')) {
                    $table->bigInteger('estimate_no_meter_billing')->nullable();
                }

                if (! Schema::hasColumn($name, 'estimate_system_count')) {
                    $table->unsignedInteger('estimate_system_count')->nullable();
                }

                if (! Schema::hasColumn($name, 'estimate_system_billing')) {
                    $table->bigInteger('estimate_system_billing')->nullable();
                }
            });
        }

        if (Schema::hasTable('com_uploads') && ! Schema::hasColumn('com_uploads', 'estimates_split')) {
            Schema::table('com_uploads', function (Blueprint $table) {
                // False for every month read so far: its rows hold ESTIMATED for both estimates.
                $table->boolean('estimates_split')->default(false);
            });
        }

        $this->restoreDisconnected(Vocabulary::DISCONNECTED_STATUSES);
    }

    public function down(): void
    {
        foreach (self::FACT_TABLES as $name) {
            if (! Schema::hasTable($name)) {
                continue;
            }

            $columns = array_values(array_filter(
                ['unbilled_billing', 'estimated_billing', 'estimate_no_meter_count', 'estimate_no_meter_billing', 'estimate_system_count', 'estimate_system_billing'],
                fn ($column) => Schema::hasColumn($name, $column),
            ));

            if ($columns !== []) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }

        if (Schema::hasTable('com_uploads') && Schema::hasColumn('com_uploads', 'estimates_split')) {
            Schema::table('com_uploads', fn (Blueprint $table) => $table->dropColumn('estimates_split'));
        }

        // The list before this change.
        $this->restoreDisconnected(['DISC', 'DISN', 'DISO']);
    }

    /** @param list<string> $statuses */
    private function restoreDisconnected(array $statuses): void
    {
        if (! Schema::hasTable('com_customer_months')) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($statuses), '?'));
        DB::table('com_customer_months')->where('is_disconnected', true)->whereRaw("UPPER(TRIM(COALESCE(account_status, ''))) NOT IN ($placeholders)", $statuses)->update(['is_disconnected' => false]);
        DB::table('com_customer_months')->where('is_disconnected', false)->whereRaw("UPPER(TRIM(COALESCE(account_status, ''))) IN ($placeholders)", $statuses)->update(['is_disconnected' => true]);
    }
};
