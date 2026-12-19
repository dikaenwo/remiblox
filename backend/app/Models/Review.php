<?php

namespace App\Models;

use App\Support\InputSanitizer;
use Illuminate\Database\Eloquent\Model;

class Review extends Model
{
    protected $fillable = [
        'order_code',
        'customer_name',
        'initials',
        'avatar_bg',
        'avatar_url',
        'display_date',
        'rating',
        'comment',
        'is_visible',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'is_visible' => 'boolean',
        ];
    }

    public function toApiArray(?string $fallbackAvatarUrl = null): array
    {
        $resolvedAvatar = InputSanitizer::sanitizeRobloxAvatarUrl($this->avatar_url ?: $fallbackAvatarUrl);

        return [
            'id' => (int) $this->id,
            'name' => $this->customer_name,
            'initials' => $this->initials,
            'avatarBg' => $this->avatar_bg,
            'avatarUrl' => $resolvedAvatar,
            'date' => $this->display_date,
            'rating' => (int) $this->rating,
            'comment' => $this->comment,
        ];
    }

    public function toAdminArray(?string $orderStatus = null, ?string $fallbackAvatarUrl = null): array
    {
        return [
            ...$this->toApiArray($fallbackAvatarUrl),
            'orderCode' => $this->order_code,
            'isVisible' => (bool) $this->is_visible,
            'orderStatus' => $orderStatus,
        ];
    }
}
