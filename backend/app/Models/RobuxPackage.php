<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RobuxPackage extends Model
{
    protected $fillable = [
        'code',
        'robux',
        'price',
        'badge',
        'badge_variant',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'robux' => 'integer',
            'price' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function toApiArray(): array
    {
        $data = [
            'id' => $this->code,
            'robux' => (int) $this->robux,
            'price' => (int) $this->price,
        ];

        if ($this->badge) {
            $data['badge'] = $this->badge;
        }
        if ($this->badge_variant) {
            $data['badgeVariant'] = $this->badge_variant;
        }

        return $data;
    }
}
