<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromoCode extends Model
{
    protected $fillable = [
        'code',
        'type',
        'value',
        'min_spend',
        'label',
        'is_active',
        'used_count',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'min_spend' => 'integer',
            'is_active' => 'boolean',
            'used_count' => 'integer',
        ];
    }

    public function toApiArray(): array
    {
        return [
            'code' => $this->code,
            'type' => $this->type,
            'value' => (int) $this->value,
            'minSpend' => (int) $this->min_spend,
            'label' => $this->label,
        ];
    }
}
