<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distribution (docs/22-module-distribution.md), Phase 1: Supply Input Volumes.
 *
 * - `dist_supply_points`: a water supply point of a region (e.g. "AMASAMAN SIV"). Name unique per region through `name_key`
 *   (trimmed, single-spaced, lower case). Never deleted, only deactivated. The region is fixed once created.
 * - `dist_siv_readings`: one month of one supply point: the meter at the start (initial) and the end (final) of the month, in m3
 *   to 3 decimals. `volume_supplied` is written ONLY by SivService (final - initial with bcmath). Nothing is deleted: a wrong
 *   month is voided with a reason. `live_period` equals `period_month` while the row is live and is NULL once voided, so the
 *   unique (supply_point_id, live_period) index allows one live row per month (MySQL has no partial indexes; several NULLs are
 *   allowed in a unique index on both MySQL and SQLite) and a void frees the month.
 *
 * regions, districts and users all have BIGINT UNSIGNED ids (`$table->id()`), so foreignId() is the matching width here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dist_supply_points')) {
            Schema::create('dist_supply_points', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('name_key', 120);
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->foreignId('district_id')->nullable()->constrained('districts')->restrictOnDelete();
                $table->boolean('is_active')->default(true)->index();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['region_id', 'name_key'], 'dist_supply_points_region_name_unique');
            });
        }

        if (! Schema::hasTable('dist_siv_readings')) {
            Schema::create('dist_siv_readings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supply_point_id')->constrained('dist_supply_points')->restrictOnDelete();
                // Copied from the supply point when the reading is written (the supply point's place never changes).
                $table->foreignId('region_id')->constrained('regions')->restrictOnDelete();
                $table->foreignId('district_id')->nullable()->constrained('districts')->restrictOnDelete();
                $table->date('period_month');
                $table->date('live_period')->nullable();
                $table->decimal('initial_volume', 15, 3);
                $table->decimal('final_volume', 15, 3);
                $table->decimal('volume_supplied', 15, 3);
                $table->unsignedInteger('lock_version')->default(1);
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('voided_at')->nullable();
                $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('void_reason', 500)->nullable();
                $table->timestamps();

                $table->unique(['supply_point_id', 'live_period'], 'dist_siv_readings_live_month_unique');
                $table->index(['supply_point_id', 'period_month'], 'dist_siv_readings_point_month');
                $table->index(['region_id', 'period_month'], 'dist_siv_readings_region_month');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dist_siv_readings');
        Schema::dropIfExists('dist_supply_points');
    }
};
