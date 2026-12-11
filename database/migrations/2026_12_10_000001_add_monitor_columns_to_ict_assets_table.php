<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitors: the computer one is connected to (host_asset_id, written only by MonitorLinkService) and its screen size.
 * The foreign key is nullOnDelete as a safety net only: the app refuses to delete a computer that still has monitors.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ict_assets')) {
            return;
        }

        Schema::table('ict_assets', function (Blueprint $table) {
            if (! Schema::hasColumn('ict_assets', 'host_asset_id')) {
                $table->foreignId('host_asset_id')->nullable()->constrained('ict_assets')->nullOnDelete();
            }

            if (! Schema::hasColumn('ict_assets', 'screen_size_inches')) {
                $table->decimal('screen_size_inches', 4, 1)->nullable();
            }
        });

        if (! Schema::hasIndex('ict_assets', 'ict_assets_host_asset_id_index')) {
            Schema::table('ict_assets', function (Blueprint $table) {
                $table->index('host_asset_id', 'ict_assets_host_asset_id_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('ict_assets')) {
            return;
        }

        if (Schema::hasColumn('ict_assets', 'host_asset_id')) {
            Schema::table('ict_assets', function (Blueprint $table) {
                $table->dropForeign(['host_asset_id']);
            });
        }

        if (Schema::hasIndex('ict_assets', 'ict_assets_host_asset_id_index')) {
            Schema::table('ict_assets', function (Blueprint $table) {
                $table->dropIndex('ict_assets_host_asset_id_index');
            });
        }

        Schema::table('ict_assets', function (Blueprint $table) {
            foreach (['host_asset_id', 'screen_size_inches'] as $column) {
                if (Schema::hasColumn('ict_assets', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
