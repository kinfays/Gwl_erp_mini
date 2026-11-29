<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commercial monthly targets (docs/23-module-commercial.md section 2.2): ONE monthly value per district, group (private | mda),
 * KPI (sales | billing | collection) and year. That value is the target of every month of the year; the year's target is the
 * value x 12, worked out by CommercialKpiService (never stored). Total (Private + Government) is never stored either.
 *
 * - Sales are m3 (`monthly_m3`, decimal(15,3), bcmath); billing and collection are integer pesewas (`monthly_pesewas`). A row
 *   holds exactly the one column of its KPI; TargetService (the only writer) keeps it that way.
 * - A blank target is NO row (never 0); clearing a target deletes its row.
 * - The old yearly table `com_targets` is left untouched and unread on purpose: its figures were Private + Government
 *   combined and cannot be split, so nothing is converted. It is dropped by a later cleanup migration.
 *
 * regions, districts and users all have BIGINT UNSIGNED ids (`$table->id()`), so foreignId() is the matching width.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('com_district_monthly_targets')) {
            return;
        }

        Schema::create('com_district_monthly_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
            $table->foreignId('district_id')->constrained('districts')->restrictOnDelete();
            $table->string('segment', 10);
            $table->string('kpi', 12);
            $table->unsignedSmallInteger('year');
            $table->decimal('monthly_m3', 15, 3)->nullable();
            $table->bigInteger('monthly_pesewas')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['district_id', 'segment', 'kpi', 'year'], 'com_dmt_district_segment_kpi_year_unique');
            $table->index(['region_id', 'year'], 'com_dmt_region_year');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('com_district_monthly_targets');
    }
};
