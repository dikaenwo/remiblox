<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_channel', 16)->nullable()->after('payment_tab');
            $table->string('buyer_email', 120)->nullable()->after('roblox_avatar_url');
            $table->string('buyer_phone', 32)->nullable()->after('buyer_email');

            $table->string('duitku_reference', 128)->nullable()->index()->after('status');
            $table->text('duitku_payment_url')->nullable()->after('duitku_reference');
            $table->string('duitku_va_number', 128)->nullable()->after('duitku_payment_url');
            $table->text('duitku_qr_string')->nullable()->after('duitku_va_number');
            $table->timestamp('duitku_expired_at')->nullable()->after('duitku_qr_string');
            $table->string('duitku_status_code', 16)->nullable()->after('duitku_expired_at');
            $table->string('duitku_status_message', 120)->nullable()->after('duitku_status_code');
            $table->json('duitku_raw_response')->nullable()->after('duitku_status_message');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'payment_channel',
                'buyer_email',
                'buyer_phone',
                'duitku_reference',
                'duitku_payment_url',
                'duitku_va_number',
                'duitku_qr_string',
                'duitku_expired_at',
                'duitku_status_code',
                'duitku_status_message',
                'duitku_raw_response',
            ]);
        });
    }
};
