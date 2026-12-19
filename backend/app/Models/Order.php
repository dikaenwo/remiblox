<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = [
        'order_code',
        'mode',
        'roblox_username',
        'roblox_display_name',
        'roblox_user_id',
        'roblox_avatar_url',
        'buyer_email',
        'buyer_phone',
        'client_ip_hash',
        'device_hash',
        'encrypted_login_password',
        'encrypted_backup_code',
        'age_category',
        'note',
        'robux',
        'payment_tab',
        'payment_channel',
        'payment_label',
        'payment_provider',
        'promo_code',
        'subtotal',
        'discount',
        'fee',
        'total',
        'status',
        'sumopod_payment_id',
        'sumopod_payment_url',
        'sumopod_payment_code',
        'sumopod_status',
        'sumopod_fee',
        'sumopod_net_amount',
        'sumopod_expired_at',
        'sumopod_raw_response',
        'stock_deducted',
        'paid_at',
        'delivered_at',
        'robux_job_id',
        'robux_status',
        'robux_error',
        'proof_image',
        'robux_proofs',
    ];

    protected $hidden = [
        'client_ip_hash',
        'device_hash',
        'encrypted_login_password',
        'encrypted_backup_code',
        'duitku_raw_response',
        'sumopod_raw_response',
    ];

    protected function casts(): array
    {
        return [
            'roblox_user_id' => 'integer',
            'robux' => 'integer',
            'subtotal' => 'integer',
            'discount' => 'integer',
            'fee' => 'integer',
            'total' => 'integer',
            'sumopod_fee' => 'integer',
            'sumopod_net_amount' => 'integer',
            'stock_deducted' => 'boolean',
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
            'sumopod_expired_at' => 'datetime',
            'sumopod_raw_response' => 'array',
            'robux_proofs' => 'array',
        ];
    }

    public function toApiArray(): array
    {
        $payload = [
            'id' => $this->order_code,
            'createdAt' => $this->created_at?->toISOString() ?? now()->toISOString(),
            'mode' => $this->mode,
            'username' => $this->roblox_username,
            'robux' => (int) $this->robux,
            'paymentTab' => $this->payment_tab,
            'paymentChannel' => $this->payment_channel,
            'paymentLabel' => $this->payment_label,
            'subtotal' => (int) $this->subtotal,
            'discount' => (int) $this->discount,
            'fee' => (int) $this->fee,
            'total' => (int) $this->total,
            'status' => $this->status,
        ];

        if ($this->roblox_display_name) {
            $payload['displayName'] = $this->roblox_display_name;
        }
        if ($this->roblox_user_id) {
            $payload['robloxUserId'] = (int) $this->roblox_user_id;
        }
        if ($this->roblox_avatar_url) {
            $payload['avatarUrl'] = $this->roblox_avatar_url;
        }
        if ($this->age_category) {
            $payload['ageCategory'] = $this->age_category;
        }
        if ($this->note) {
            $payload['note'] = $this->note;
        }
        if ($this->promo_code) {
            $payload['promoUsed'] = $this->promo_code;
        }

        if (
            $this->sumopod_payment_id ||
            $this->sumopod_payment_url ||
            $this->sumopod_payment_code
        ) {
            $payload['payment'] = [
                'provider' => 'sumopod',
                'env' => config('services.sumopod.env', 'production'),
                'paymentId' => $this->sumopod_payment_id,
                'channel' => $this->payment_channel ?: 'QRIS',
                'paymentUrl' => $this->sumopod_payment_url,
                'paymentCode' => $this->sumopod_payment_code,
                'status' => $this->sumopod_status ?: 'pending',
                'fee' => $this->sumopod_fee,
                'netAmount' => $this->sumopod_net_amount,
                'expiredAt' => $this->sumopod_expired_at?->toISOString(),
            ];
        }

        if (
            $this->robux_job_id ||
            $this->robux_status ||
            $this->proof_image ||
            ! empty($this->robux_proofs)
        ) {
            $payload['robuxWorker'] = [
                'jobId' => $this->robux_job_id,
                'status' => $this->robux_status,
                'error' => $this->robux_error,
                'proofImage' => $this->proof_image,
                'proofs' => $this->robux_proofs ?: [],
            ];
        }

        return $payload;
    }

    /**
     * Admin-only representation including private buyer contact details (WhatsApp & Email).
     * Never used in public storefront or tracking endpoints.
     */
    public function toAdminApiArray(): array
    {
        $payload = $this->toApiArray();
        if ($this->buyer_email) {
            $payload['buyerEmail'] = $this->buyer_email;
        }
        if ($this->buyer_phone) {
            $payload['buyerPhone'] = $this->buyer_phone;
        }

        return $payload;
    }
}
