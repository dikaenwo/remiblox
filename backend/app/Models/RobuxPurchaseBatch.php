<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RobuxPurchaseBatch extends Model
{
    public const CATEGORY_ROBUX_STOCK = 'robux_stock';

    public const CATEGORY_ACCOUNT = 'account';

    public const CATEGORY_ROBLOX_PLUS = 'roblox_plus';

    public const CATEGORY_OTHER = 'other';

    public const ALLOWED_CATEGORIES = [
        self::CATEGORY_ROBUX_STOCK,
        self::CATEGORY_ACCOUNT,
        self::CATEGORY_ROBLOX_PLUS,
        self::CATEGORY_OTHER,
    ];

    protected $fillable = [
        'category',
        'purchased_at',
        'robux_amount',
        'total_cost',
        'cost_per_1000',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'purchased_at' => 'datetime',
            'robux_amount' => 'integer',
            'total_cost' => 'integer',
            'cost_per_1000' => 'integer',
        ];
    }

    public static function categoryLabel(?string $category): string
    {
        return match ($category) {
            self::CATEGORY_ACCOUNT => 'Beli Akun',
            self::CATEGORY_ROBLOX_PLUS => 'Roblox Plus',
            self::CATEGORY_OTHER => 'Modal Lainnya',
            default => 'Stok Robux',
        };
    }
}
