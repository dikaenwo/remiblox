<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->unsignedInteger('robux_cost_per_1000')->default(129295)->after('username_bulk_rate_per_100');
            $table->unsignedInteger('monthly_fixed_cost')->default(99900)->after('robux_cost_per_1000');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn(['robux_cost_per_1000', 'monthly_fixed_cost']);
        });
    }
};
