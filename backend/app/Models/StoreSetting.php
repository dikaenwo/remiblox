<?php

namespace App\Models;

use App\Support\RobuxPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class StoreSetting extends Model
{
    protected $fillable = [
        'store_open',
        'robux_stock',
        'username_rate_per_100',
        'username_mid_rate_per_100',
        'username_bulk_rate_per_100',
        'robux_cost_per_1000',
        'monthly_fixed_cost',
        'robux_auto_fulfill',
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
        'encrypted_sumopod_webhook_token',
        'encrypted_sumopod_webhook_secret',
    ];

    protected $hidden = [
        'encrypted_sumopod_webhook_token',
        'encrypted_sumopod_webhook_secret',
    ];

    protected function casts(): array
    {
        return [
            'store_open' => 'boolean',
            'robux_stock' => 'integer',
            'username_rate_per_100' => 'integer',
            'username_mid_rate_per_100' => 'integer',
            'username_bulk_rate_per_100' => 'integer',
            'robux_cost_per_1000' => 'integer',
            'monthly_fixed_cost' => 'integer',
            'robux_auto_fulfill' => 'boolean',
            'community_popup_enabled' => 'boolean',
            'community_popup_version' => 'integer',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate(
            ['id' => 1],
            [
                'store_open' => true,
                'robux_stock' => 985000,
                'username_rate_per_100' => RobuxPricing::DEFAULT_RATE_PER_100,
                'username_mid_rate_per_100' => RobuxPricing::DEFAULT_MID_RATE_PER_100,
                'username_bulk_rate_per_100' => RobuxPricing::DEFAULT_BULK_RATE_PER_100,
                'robux_cost_per_1000' => 129295,
                'monthly_fixed_cost' => 99900,
                'robux_auto_fulfill' => true,
            ]
        );
    }

    public function decryptedSumopodWebhookToken(): string
    {
        if (! empty($this->encrypted_sumopod_webhook_token)) {
            try {
                return trim(Crypt::decryptString($this->encrypted_sumopod_webhook_token));
            } catch (\Throwable) {
                return '';
            }
        }

        return trim((string) config('services.sumopod.webhook_token', ''));
    }

    public function decryptedSumopodWebhookSecret(): string
    {
        if (! empty($this->encrypted_sumopod_webhook_secret)) {
            try {
                return trim(Crypt::decryptString($this->encrypted_sumopod_webhook_secret));
            } catch (\Throwable) {
                return '';
            }
        }

        return trim((string) config('services.sumopod.webhook_secret', ''));
    }

    public static function buildStoreConfig(): array
    {
        $setting = self::current();

        $packages = RobuxPackage::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('robux')
            ->get()
            ->map(fn (RobuxPackage $pkg) => $pkg->toApiArray())
            ->values()
            ->all();

        $promos = PromoCode::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn (PromoCode $promo) => $promo->toApiArray())
            ->values()
            ->all();

        return [
            'storeOpen' => (bool) $setting->store_open,
            'robuxStock' => (int) $setting->robux_stock,
            'usernameRatePer100' => (int) $setting->username_rate_per_100,
            'usernameMidRatePer100' => (int) ($setting->username_mid_rate_per_100 ?: RobuxPricing::DEFAULT_MID_RATE_PER_100),
            'usernameBulkRatePer100' => (int) ($setting->username_bulk_rate_per_100 ?: RobuxPricing::DEFAULT_BULK_RATE_PER_100),
            'robuxAutoFulfill' => (bool) ($setting->robux_auto_fulfill ?? true),
            'communityPopup' => [
                'enabled' => (bool) ($setting->community_popup_enabled ?? true),
                'version' => (int) ($setting->community_popup_version ?: 1),
                'badge' => (string) ($setting->community_popup_badge ?: 'KOMUNITAS RESMI'),
                'title' => (string) ($setting->community_popup_title ?: 'Gabung Komunitas REMIBLOX'),
                'description' => (string) ($setting->community_popup_description ?: 'Dapatkan info flash sale Robux, kode promo eksklusif, update stok, dan giveaway terbaru langsung dari Mimin!'),
                'bannerUrl' => (string) ($setting->community_popup_banner_url ?: '/images/remiblox-community-banner.jpg'),
                'waLabel' => (string) ($setting->community_popup_wa_label ?: 'Grup WhatsApp'),
                'waUrl' => (string) ($setting->community_popup_wa_url ?? 'https://wa.me/6285924898055?text=Halo%20Mimin%20REMIBLOX!%20Saya%20mau%20gabung%20Grup%20WhatsApp%20komunitas.'),
                'igLabel' => (string) ($setting->community_popup_ig_label ?: 'Follow Instagram'),
                'igUrl' => (string) ($setting->community_popup_ig_url ?? 'https://instagram.com/remiblox.store'),
            ],
            'loginPackages' => $packages,
            'promoCodes' => $promos,
        ];
    }
}
