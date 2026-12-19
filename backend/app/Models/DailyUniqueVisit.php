<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUniqueVisit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'visit_date',
        'visitor_id',
        'first_path',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(SiteVisitor::class, 'visitor_id');
    }
}
