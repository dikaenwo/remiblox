<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 24)->default('member')->after('email');
        });

        Schema::create('store_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('store_open')->default(true);
            $table->unsignedBigInteger('robux_stock')->default(985000);
            $table->unsignedInteger('username_rate_per_100')->default(13500);
            $table->timestamps();
        });

        Schema::create('robux_packages', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->unsignedInteger('robux');
            $table->unsignedInteger('price');
            $table->string('badge', 32)->nullable();
            $table->string('badge_variant', 16)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('promo_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('type', 16); // flat | percent
            $table->unsignedInteger('value');
            $table->unsignedInteger('min_spend')->default(0);
            $table->string('label', 255);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_code', 32)->unique();
            $table->string('mode', 16)->index(); // username | login
            $table->string('roblox_username', 64)->index();
            $table->string('roblox_display_name', 120)->nullable();
            $table->unsignedBigInteger('roblox_user_id')->nullable();
            $table->text('roblox_avatar_url')->nullable();
            $table->text('encrypted_login_password')->nullable();
            $table->text('encrypted_backup_code')->nullable();
            $table->string('age_category', 16)->nullable(); // 18+ | under18
            $table->string('note', 500)->nullable();
            $table->unsignedInteger('robux');
            $table->string('payment_tab', 16); // qris | va | ewallet
            $table->string('payment_label', 120);
            $table->string('promo_code', 32)->nullable();
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('discount')->default(0);
            $table->unsignedInteger('fee')->default(0);
            $table->unsignedInteger('total');
            $table->string('status', 24)->default('pending_payment')->index();
            $table->boolean('stock_deducted')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name', 80);
            $table->string('initials', 4);
            $table->string('avatar_bg', 20)->default('#D97706');
            $table->string('display_date', 40);
            $table->unsignedTinyInteger('rating')->default(5);
            $table->text('comment');
            $table->boolean('is_visible')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('promo_codes');
        Schema::dropIfExists('robux_packages');
        Schema::dropIfExists('store_settings');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
