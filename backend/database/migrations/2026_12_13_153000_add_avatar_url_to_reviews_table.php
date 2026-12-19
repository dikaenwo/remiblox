<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            if (! Schema::hasColumn('reviews', 'avatar_url')) {
                $table->string('avatar_url', 1000)->nullable()->after('avatar_bg');
            }
        });

        // Backfill avatar_url for any existing reviews from matching orders
        if (Schema::hasTable('reviews') && Schema::hasTable('orders')) {
            $reviews = DB::table('reviews')->whereNull('avatar_url')->whereNotNull('order_code')->get();
            foreach ($reviews as $rev) {
                $avatar = DB::table('orders')
                    ->where('order_code', $rev->order_code)
                    ->value('roblox_avatar_url');
                if ($avatar) {
                    DB::table('reviews')
                        ->where('id', $rev->id)
                        ->update(['avatar_url' => $avatar]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            if (Schema::hasColumn('reviews', 'avatar_url')) {
                $table->dropColumn('avatar_url');
            }
        });
    }
};
