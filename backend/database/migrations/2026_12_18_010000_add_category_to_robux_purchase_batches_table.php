<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('robux_purchase_batches', function (Blueprint $table) {
            $table->string('category', 32)->default('robux_stock')->after('id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('robux_purchase_batches', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn('category');
        });
    }
};
