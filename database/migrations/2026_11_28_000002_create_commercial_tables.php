<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial (docs/23-module-commercial.md), rebuilt from zero on NEW `com_` tables (the old `commercial_*` tables were dropped
 * by 2026_11_26_000001_remove_commercial_module and are never reused).
 *
 * - `com_uploads`: one Detailed Billing Report file (ONE month of ONE region). `live_period` equals `period_month` while the
 *   upload is live and is NULL otherwise, so the unique (region_id, live_period) index allows one live upload per region and
 *   month (MySQL has no partial index; several NULLs are allowed in a unique index on MySQL and SQLite). Nothing is deleted:
 *   a replaced upload is voided ("replaced") and keeps its facts; only its customer rows are purged.
 * - `com_customer_months`: one row per upload x account (a read-only snapshot of the month's file). Money is integer pesewas,
 *   volumes and readings decimal(15,3). Sentinel dates (1900-01-01, 2000-01-01) are stored as NULL. Kept for
 *   `gwl.commercial_customer_months_keep` months (commercial:prune-customers). No phone or e-mail (the file has none).
 * - `com_route_facts`: one immutable row per upload x district x route x segment (private|others). A route is ALWAYS district
 *   + code: the same 4-digit code is reused by different districts.
 * - `com_category_facts`: one immutable row per upload x district x service category code.
 * - `com_meter_facts`: one immutable row per upload x district x segment x meter status (W/F/N/U).
 * - `com_targets`: the yearly Private targets of a district (sales m3, billing and collection in pesewas); NULL = no target.
 *
 * Facts and customer rows are written ONLY by BillingUploadService (model hooks refuse update/delete). regions, districts and
 * users all have BIGINT UNSIGNED ids (`$table->id()`), so foreignId() is the matching width here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('com_uploads')) {
            Schema::create('com_uploads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                // First day of the bill month. Set once the file has been read (NULL while it waits in the queue).
                $table->date('period_month')->nullable();
                $table->date('live_period')->nullable();
                // queued | processing | pending | failed | live | voided | discarded
                $table->string('status', 20)->default('queued')->index();
                $table->unsignedInteger('rows_read')->default(0);
                $table->string('progress_note', 160)->nullable();
                $table->string('original_name', 200)->nullable();
                $table->string('stored_path', 200)->nullable();
                $table->unsignedBigInteger('file_size')->default(0);
                $table->char('file_hash', 64)->index();
                $table->unsignedInteger('customer_count')->default(0);
                $table->unsignedInteger('route_count')->default(0);
                $table->unsignedInteger('district_count')->default(0);
                $table->unsignedInteger('blocker_count')->default(0);
                $table->unsignedInteger('warning_count')->default(0);
                // {blockers: [{route, field, row, expected, found, message}], warnings: [...]} (never a name or account number)
                $table->json('checks')->nullable();
                // {districts: [{district_id, name, routes, accounts, volume, billing, collection}], totals: {...}}
                $table->json('preview')->nullable();
                $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('processed_at')->nullable();
                $table->foreignId('published_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('published_at')->nullable();
                $table->timestamp('voided_at')->nullable();
                $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('void_reason', 500)->nullable();
                $table->unsignedBigInteger('replaced_by_upload_id')->nullable();
                $table->timestamp('customers_purged_at')->nullable();
                $table->timestamps();

                $table->foreign('replaced_by_upload_id')->references('id')->on('com_uploads')->nullOnDelete();
                $table->unique(['region_id', 'live_period'], 'com_uploads_live_month_unique');
                $table->index(['region_id', 'period_month'], 'com_uploads_region_month');
            });
        }

        if (! Schema::hasTable('com_customer_months')) {
            Schema::create('com_customer_months', function (Blueprint $table) {
                $table->id();
                $table->foreignId('upload_id')->constrained('com_uploads')->cascadeOnDelete();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->date('period_month');
                $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
                $table->string('route_code', 8);
                $table->unsignedInteger('row_number');
                $table->string('account_no', 20);
                $table->string('account_name', 200);
                $table->string('meter_no', 40)->nullable();
                $table->string('service_category', 10);
                $table->boolean('is_private');
                $table->string('account_status', 40)->nullable();
                $table->boolean('is_disconnected')->default(false);
                $table->char('meter_status', 1);
                $table->string('bill_status', 20)->nullable();
                $table->decimal('previous_reading', 15, 3)->nullable();
                $table->decimal('current_reading', 15, 3)->nullable();
                $table->decimal('consume', 15, 3);
                $table->bigInteger('month_total');
                $table->bigInteger('previous_balance');
                $table->bigInteger('paid_this_month');
                $table->bigInteger('adjusted');
                $table->bigInteger('balance_due');
                $table->date('last_read_date')->nullable();
                $table->date('last_pay_date')->nullable();

                $table->index(['upload_id', 'district_id', 'account_no'], 'com_cm_upload_district_account');
                $table->index(['account_no'], 'com_cm_account');
                $table->index(['upload_id', 'district_id', 'route_code'], 'com_cm_upload_route');
            });
        }

        if (! Schema::hasTable('com_route_facts')) {
            Schema::create('com_route_facts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('upload_id')->constrained('com_uploads')->cascadeOnDelete();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->date('period_month');
                $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
                $table->string('route_code', 8);
                $table->string('segment', 10);
                $this->figures($table);
                $table->unsignedInteger('unbilled_count')->default(0);
                $table->unsignedInteger('estimated_count')->default(0);
                $table->unsignedInteger('estimated_faulty_count')->default(0);
                $table->unsignedInteger('faulty_or_no_meter_count')->default(0);
                $table->unsignedInteger('disconnected_count')->default(0);

                $table->unique(['upload_id', 'district_id', 'route_code', 'segment'], 'com_route_facts_unique');
                $table->index(['district_id', 'period_month'], 'com_route_facts_district_month');
            });
        }

        if (! Schema::hasTable('com_category_facts')) {
            Schema::create('com_category_facts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('upload_id')->constrained('com_uploads')->cascadeOnDelete();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->date('period_month');
                $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
                $table->string('service_category', 10);
                $table->boolean('is_private');
                $this->figures($table);
                $table->unsignedInteger('unbilled_count')->default(0);
                $table->unsignedInteger('estimated_count')->default(0);
                $table->unsignedInteger('estimated_faulty_count')->default(0);
                $table->unsignedInteger('faulty_or_no_meter_count')->default(0);
                $table->unsignedInteger('disconnected_count')->default(0);

                $table->unique(['upload_id', 'district_id', 'service_category'], 'com_category_facts_unique');
                $table->index(['district_id', 'period_month'], 'com_category_facts_district_month');
            });
        }

        if (! Schema::hasTable('com_meter_facts')) {
            Schema::create('com_meter_facts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('upload_id')->constrained('com_uploads')->cascadeOnDelete();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->date('period_month');
                $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
                $table->string('segment', 10);
                $table->char('meter_status', 1);
                $table->unsignedInteger('accounts')->default(0);
                $table->unsignedInteger('estimated_count')->default(0);
                $table->bigInteger('billing')->default(0);
                $table->bigInteger('collection')->default(0);

                $table->unique(['upload_id', 'district_id', 'segment', 'meter_status'], 'com_meter_facts_unique');
            });
        }

        if (! Schema::hasTable('com_targets')) {
            Schema::create('com_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
                $table->unsignedSmallInteger('year');
                $table->decimal('sales_m3', 15, 3)->nullable();
                $table->bigInteger('billing_pesewas')->nullable();
                $table->bigInteger('collection_pesewas')->nullable();
                $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['district_id', 'year'], 'com_targets_district_year_unique');
                $table->index(['region_id', 'year'], 'com_targets_region_year');
            });
        }
    }

    /** The figures every fact row carries. */
    private function figures(Blueprint $table): void
    {
        $table->unsignedInteger('accounts')->default(0);
        $table->unsignedInteger('billed_accounts')->default(0);
        $table->decimal('volume', 15, 3)->default(0);
        $table->bigInteger('water_charge')->default(0);
        $table->bigInteger('billing')->default(0);
        $table->bigInteger('collection')->default(0);
        $table->bigInteger('owed_balance')->default(0);
        $table->bigInteger('credit_balance')->default(0);
        $table->unsignedInteger('owing_accounts')->default(0);
    }

    public function down(): void
    {
        Schema::dropIfExists('com_targets');
        Schema::dropIfExists('com_meter_facts');
        Schema::dropIfExists('com_category_facts');
        Schema::dropIfExists('com_route_facts');
        Schema::dropIfExists('com_customer_months');
        Schema::dropIfExists('com_uploads');
    }
};
