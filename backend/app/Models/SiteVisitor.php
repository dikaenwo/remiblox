<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiteVisitor extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'visitor_hash',
        'ip_ua_hash',
        'first_path',
        'last_path',
        'referrer_host',
        'device_type',
        'visit_days',
        'first_seen_at',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'visit_days' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function dailyVisits(): HasMany
    {
        return $this->hasMany(DailyUniqueVisit::class, 'visitor_id');
    }
}
