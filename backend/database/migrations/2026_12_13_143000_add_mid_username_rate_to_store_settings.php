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
            if (! Schema::hasColumn('store_settings', 'username_mid_rate_per_100')) {
                $table->unsignedInteger('username_mid_rate_per_100')
                    ->default(15200)
                    ->after('username_rate_per_100');
            }
        });

        // Apply Opsi A 3-tier defaults (160 for 10-100, 152 for 101-499, 148 for >=500)
        if (Schema::hasTable('store_settings')) {
            DB::table('store_settings')
                ->where('id', 1)
                ->update([
                    'username_rate_per_100' => 16000,
                    'username_mid_rate_per_100' => 15200,
                    'username_bulk_rate_per_100' => 14800,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            if (Schema::hasColumn('store_settings', 'username_mid_rate_per_100')) {
                $table->dropColumn('username_mid_rate_per_100');
            }
        });
    }
};
