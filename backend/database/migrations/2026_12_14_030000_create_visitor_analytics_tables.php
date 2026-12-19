<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visitors', function (Blueprint $table) {
            $table->id();
            $table->string('visitor_hash', 64)->unique();
            $table->string('ip_ua_hash', 64)->index();
            $table->string('first_path', 120)->nullable();
            $table->string('last_path', 120)->nullable();
            $table->string('referrer_host', 120)->nullable();
            $table->string('device_type', 16)->default('desktop');
            $table->unsignedInteger('visit_days')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
        });

        Schema::create('daily_unique_visits', function (Blueprint $table) {
            $table->id();
            $table->string('visit_date', 10)->index();
            $table->foreignId('visitor_id')->constrained('site_visitors')->cascadeOnDelete();
            $table->string('first_path', 120)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['visit_date', 'visitor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_unique_visits');
        Schema::dropIfExists('site_visitors');
    }
};
