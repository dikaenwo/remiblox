<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_provider', 32)->default('sumopod')->after('payment_label');
            $table->string('sumopod_payment_id', 120)->nullable()->index()->after('payment_provider');
            $table->text('sumopod_payment_url')->nullable()->after('sumopod_payment_id');
            $table->text('sumopod_payment_code')->nullable()->after('sumopod_payment_url');
            $table->string('sumopod_status', 40)->nullable()->after('sumopod_payment_code');
            $table->unsignedInteger('sumopod_fee')->nullable()->after('sumopod_status');
            $table->unsignedInteger('sumopod_net_amount')->nullable()->after('sumopod_fee');
            $table->timestamp('sumopod_expired_at')->nullable()->after('sumopod_net_amount');
            $table->json('sumopod_raw_response')->nullable()->after('sumopod_expired_at');

            $table->string('robux_job_id', 80)->nullable()->index()->after('delivered_at');
            $table->string('robux_status', 40)->nullable()->after('robux_job_id');
            $table->text('robux_error')->nullable()->after('robux_status');
            $table->string('proof_image', 500)->nullable()->after('robux_error');
            $table->json('robux_proofs')->nullable()->after('proof_image');
        });

        Schema::table('store_settings', function (Blueprint $table) {
            $table->boolean('robux_auto_fulfill')->default(true)->after('username_rate_per_100');
            $table->text('encrypted_sumopod_webhook_token')->nullable()->after('robux_auto_fulfill');
            $table->text('encrypted_sumopod_webhook_secret')->nullable()->after('encrypted_sumopod_webhook_token');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn([
                'robux_auto_fulfill',
                'encrypted_sumopod_webhook_token',
                'encrypted_sumopod_webhook_secret',
            ]);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['sumopod_payment_id']);
            $table->dropIndex(['robux_job_id']);
            $table->dropColumn([
                'payment_provider',
                'sumopod_payment_id',
                'sumopod_payment_url',
                'sumopod_payment_code',
                'sumopod_status',
                'sumopod_fee',
                'sumopod_net_amount',
                'sumopod_expired_at',
                'sumopod_raw_response',
                'robux_job_id',
                'robux_status',
                'robux_error',
                'proof_image',
                'robux_proofs',
            ]);
        });
    }
};
