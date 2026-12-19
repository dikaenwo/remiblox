<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'event_type',
        'severity',
        'ip_address',
        'country',
        'path',
        'user_agent',
        'summary',
        'meta',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function toAdminArray(): array
    {
        return [
            'id' => (int) $this->id,
            'eventType' => (string) $this->event_type,
            'severity' => (string) $this->severity,
            'ipAddress' => (string) ($this->ip_address ?: '-'),
            'country' => (string) ($this->country ?: '-'),
            'path' => (string) ($this->path ?: '/'),
            'summary' => (string) $this->summary,
            'meta' => is_array($this->meta) ? $this->meta : [],
            'createdAt' => $this->created_at?->toISOString() ?? now()->toISOString(),
        ];
    }
}
