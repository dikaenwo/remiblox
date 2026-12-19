<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->boolean('community_popup_enabled')->default(true)->after('robux_auto_fulfill');
            $table->unsignedInteger('community_popup_version')->default(1)->after('community_popup_enabled');
            $table->string('community_popup_badge', 60)->default('KOMUNITAS RESMI')->after('community_popup_version');
            $table->string('community_popup_title', 120)->default('Gabung Komunitas REMIBLOX')->after('community_popup_badge');
            $table->string('community_popup_description', 400)
                ->default('Dapatkan info flash sale Robux, kode promo eksklusif, update stok, dan giveaway terbaru langsung dari Mimin!')
                ->after('community_popup_title');
            $table->string('community_popup_banner_url', 255)
                ->default('/images/remiblox-community-banner.jpg')
                ->after('community_popup_description');
            $table->string('community_popup_wa_label', 40)->default('Grup WhatsApp')->after('community_popup_banner_url');
            $table->string('community_popup_wa_url', 500)
                ->default('https://wa.me/6285924898055?text=Halo%20Mimin%20REMIBLOX!%20Saya%20mau%20gabung%20Grup%20WhatsApp%20komunitas.')
                ->after('community_popup_wa_label');
            $table->string('community_popup_ig_label', 40)->default('Follow Instagram')->after('community_popup_wa_url');
            $table->string('community_popup_ig_url', 500)
                ->default('https://instagram.com/remiblox.store')
                ->after('community_popup_ig_label');
        });
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn([
                'community_popup_enabled',
                'community_popup_version',
                'community_popup_badge',
                'community_popup_title',
                'community_popup_description',
                'community_popup_banner_url',
                'community_popup_wa_label',
                'community_popup_wa_url',
                'community_popup_ig_label',
                'community_popup_ig_url',
            ]);
        });
    }
};
