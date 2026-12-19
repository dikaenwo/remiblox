<?php

namespace App\Support;

use App\Models\PromoCode;
use App\Models\RobuxPackage;
use App\Models\StoreSetting;

class DefaultStoreData
{
    public static function settings(): array
    {
        return [
            'store_open' => true,
            'robux_stock' => 985000,
            'username_rate_per_100' => RobuxPricing::DEFAULT_RATE_PER_100,
            'username_mid_rate_per_100' => RobuxPricing::DEFAULT_MID_RATE_PER_100,
            'username_bulk_rate_per_100' => RobuxPricing::DEFAULT_BULK_RATE_PER_100,
        ];
    }

    public static function loginPackages(): array
    {
        return [
            ['code' => 'lgn-80', 'robux' => 80, 'price' => 15500, 'badge' => 'POPULER', 'badge_variant' => 'gold', 'sort_order' => 1],
            ['code' => 'lgn-160', 'robux' => 160, 'price' => 30500, 'badge' => null, 'badge_variant' => null, 'sort_order' => 2],
            ['code' => 'lgn-240', 'robux' => 240, 'price' => 45500, 'badge' => null, 'badge_variant' => null, 'sort_order' => 3],
            ['code' => 'lgn-320', 'robux' => 320, 'price' => 60500, 'badge' => 'HEMAT', 'badge_variant' => 'amber', 'sort_order' => 4],
            ['code' => 'lgn-400', 'robux' => 400, 'price' => 75000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 5],
            ['code' => 'lgn-500', 'robux' => 500, 'price' => 77500, 'badge' => 'STARTER', 'badge_variant' => 'emerald', 'sort_order' => 6],
            ['code' => 'lgn-800', 'robux' => 800, 'price' => 124000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 7],
            ['code' => 'lgn-1000', 'robux' => 1000, 'price' => 154000, 'badge' => 'BEST VALUE', 'badge_variant' => 'gold', 'sort_order' => 8],
            ['code' => 'lgn-1500', 'robux' => 1500, 'price' => 230000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 9],
            ['code' => 'lgn-2000', 'robux' => 2000, 'price' => 305000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 10],
            ['code' => 'lgn-3000', 'robux' => 3000, 'price' => 455000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 11],
            ['code' => 'lgn-4500', 'robux' => 4500, 'price' => 679000, 'badge' => 'SULTAN', 'badge_variant' => 'gold', 'sort_order' => 12],
            ['code' => 'lgn-5250', 'robux' => 5250, 'price' => 789000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 13],
            ['code' => 'lgn-10000', 'robux' => 10000, 'price' => 1495000, 'badge' => 'BEST SULTAN', 'badge_variant' => 'amber', 'sort_order' => 14],
            ['code' => 'lgn-15000', 'robux' => 15000, 'price' => 2230000, 'badge' => null, 'badge_variant' => null, 'sort_order' => 15],
            ['code' => 'lgn-22500', 'robux' => 22500, 'price' => 3290000, 'badge' => 'RAJA SULTAN', 'badge_variant' => 'dark', 'sort_order' => 16],
        ];
    }

    public static function promoCodes(): array
    {
        return [
            [
                'code' => 'REMIGOLD',
                'type' => 'flat',
                'value' => 2500,
                'min_spend' => 10000,
                'label' => 'Potongan Rp 2.500 spesial member REMIBLOX!',
            ],
            [
                'code' => 'BACONKAYA',
                'type' => 'percent',
                'value' => 5,
                'min_spend' => 25000,
                'label' => 'Diskon 5% langsung untuk pembelian Robux di REMIBLOX!',
            ],
            [
                'code' => 'SULTAN5K',
                'type' => 'flat',
                'value' => 5000,
                'min_spend' => 60000,
                'label' => 'Diskon Rp 5.000 untuk pembelian mulai Rp 60.000!',
            ],
        ];
    }

    public static function resetStoreDefaults(): void
    {
        $setting = StoreSetting::current();
        $setting->update(self::settings());

        foreach (self::loginPackages() as $pkg) {
            RobuxPackage::query()->updateOrCreate(
                ['code' => $pkg['code']],
                [
                    'robux' => $pkg['robux'],
                    'price' => $pkg['price'],
                    'badge' => $pkg['badge'],
                    'badge_variant' => $pkg['badge_variant'],
                    'sort_order' => $pkg['sort_order'],
                    'is_active' => true,
                ]
            );
        }

        PromoCode::query()->delete();
        foreach (self::promoCodes() as $promo) {
            PromoCode::query()->create([
                'code' => $promo['code'],
                'type' => $promo['type'],
                'value' => $promo['value'],
                'min_spend' => $promo['min_spend'],
                'label' => $promo['label'],
                'is_active' => true,
            ]);
        }
    }
}
