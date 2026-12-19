<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('robux_purchase_batches', function (Blueprint $table) {
            $table->id();
            $table->timestamp('purchased_at')->index();
            $table->unsignedInteger('robux_amount');
            $table->unsignedBigInteger('total_cost');
            $table->unsignedInteger('cost_per_1000');
            $table->string('note', 180)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('robux_purchase_batches');
    }
};
