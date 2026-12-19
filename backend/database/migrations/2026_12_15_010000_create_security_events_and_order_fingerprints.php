<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 64)->index();
            $table->string('severity', 16)->default('medium')->index();
            $table->string('ip_address', 64)->nullable()->index();
            $table->string('country', 8)->nullable();
            $table->string('path', 180)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('summary', 255);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->index();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('client_ip_hash', 64)->nullable()->index()->after('buyer_phone');
            $table->string('device_hash', 64)->nullable()->index()->after('client_ip_hash');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['client_ip_hash', 'device_hash']);
        });

        Schema::dropIfExists('security_events');
    }
};
