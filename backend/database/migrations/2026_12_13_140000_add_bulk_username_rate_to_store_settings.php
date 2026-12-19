<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('store_settings', 'username_bulk_rate_per_100')) {
                $table->unsignedInteger('username_bulk_rate_per_100')
                    ->default(14000)
                    ->after('username_rate_per_100');
            }
        });

        // Update active store setting row to the requested 2-tier rate (145/R$ <=100, 140/R$ >100)
        if (Schema::hasTable('store_settings')) {
            DB::table('store_settings')
                ->where('id', 1)
                ->update([
                    'username_rate_per_100' => 14500,
                    'username_bulk_rate_per_100' => 14000,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            if (Schema::hasColumn('store_settings', 'username_bulk_rate_per_100')) {
                $table->dropColumn('username_bulk_rate_per_100');
            }
        });
    }
};
