<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AssignDeviceToken;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\StoreSetting;
use App\Services\RobloxService;
use App\Services\SecurityAuditService;
use App\Services\SumoPodService;
use App\Support\InputSanitizer;
use App\Support\RobuxPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    private const MAX_PENDING_ORDERS_WINDOW_MINUTES = 30;

    private const MAX_PENDING_ORDERS_PER_ACTOR = 3;

    public function store(Request $request, SumoPodService $sumopod, RobloxService $robloxService): JsonResponse
    {
        // 0. Honeypot trap for automated order-spam bots
        if (trim((string) $request->input('website', '')) !== '' || trim((string) $request->input('hp_field', '')) !== '') {
            SecurityAuditService::record(
                $request,
                'fake_order_blocked',
                'high',
                'Bot orderan fiktif terdeteksi lewat honeypot'
            );

            return response()->json([
                'message' => 'Permintaan tidak valid.',
            ], 422);
        }

        $setting = StoreSetting::current();

        if (! $setting->store_open) {
            return response()->json([
                'message' => 'Toko REMIBLOX sedang maintenance sementara. Silakan coba lagi sebentar ya.',
            ], 422);
        }

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['username'])],
            'username' => ['required', 'string', 'min:3', 'max:40', 'regex:/^@?(?:[A-Za-z0-9_]{3,20}|roblox_user_\d{1,25})$/i'],
            'displayName' => ['nullable', 'string', 'max:120'],
            'robloxUserId' => ['nullable', 'integer', 'min:1'],
            'avatarUrl' => ['nullable', 'url', 'max:1000'],
            'buyerEmail' => ['required', 'email', 'max:120'],
            'buyerPhone' => ['required', 'string', 'min:8', 'max:24', 'regex:/^[0-9+\-\s]+$/'],
            'robux' => ['required', 'integer', 'min:10', 'max:5000', 'multiple_of:10'],
            'ageCategory' => ['nullable', Rule::in(['18+', 'under18'])],
            'note' => ['nullable', 'string', 'max:500'],
            'paymentTab' => ['nullable', Rule::in(['qris', 'va', 'ewallet'])],
            'paymentChannel' => ['nullable', 'string', 'max:16'],
            'promoCode' => ['nullable', 'string', 'max:32'],
        ], [
            'mode.in' => 'Saat ini REMIBLOX hanya melayani Top Up Robux Via Username (tanpa password).',
            'username.regex' => 'Format username Roblox tidak valid (hanya huruf, angka, dan underscore).',
            'robux.multiple_of' => 'Nominal Robux wajib kelipatan 10 (contoh: 10, 20, 30, 50, 100).',
            'buyerEmail.required' => 'Mohon masukkan alamat Email aktif untuk menerima bukti pembayaran.',
            'buyerEmail.email' => 'Format alamat Email tidak valid.',
            'buyerPhone.required' => 'Mohon masukkan nomor WhatsApp/HP aktif.',
            'buyerPhone.min' => 'Nomor WhatsApp minimal 8 digit.',
            'buyerPhone.regex' => 'Nomor WhatsApp hanya boleh berisi angka.',
        ]);

        // 1. Authoritative server-side Roblox user verification (prevents fake/non-existent username spam)
        $cleanUsername = ltrim(trim($validated['username']), '@');
        $cleanDisplayName = InputSanitizer::cleanText($validated['displayName'] ?? null, 120);
        $cleanAvatarUrl = InputSanitizer::sanitizeRobloxAvatarUrl($validated['avatarUrl'] ?? null);
        $verifiedUserId = isset($validated['robloxUserId']) ? (int) $validated['robloxUserId'] : null;

        if (! str_starts_with(strtolower($cleanUsername), 'roblox_user_')) {
            $lookup = $robloxService->lookupUsername($cleanUsername);
            if ($lookup['status'] === 200 && ! empty($lookup['payload']['found'])) {
                if (! empty($lookup['payload']['isBanned'])) {
                    SecurityAuditService::record(
                        $request,
                        'fake_order_blocked',
                        'medium',
                        "Order ditolak: akun Roblox @{$cleanUsername} berstatus banned",
                        ['username' => $cleanUsername]
                    );

                    return response()->json([
                        'message' => "Akun Roblox @{$cleanUsername} sedang berstatus banned dan tidak bisa menerima Robux.",
                    ], 422);
                }

                // Authoritative server values override any client-spoofed profile fields
                $cleanUsername = (string) ($lookup['payload']['username'] ?? $cleanUsername);
                $cleanDisplayName = InputSanitizer::cleanText(
                    (string) ($lookup['payload']['displayName'] ?? $cleanDisplayName ?? $cleanUsername),
                    120
                );
                $verifiedUserId = (int) ($lookup['payload']['id'] ?? $verifiedUserId);
                $serverAvatar = InputSanitizer::sanitizeRobloxAvatarUrl((string) ($lookup['payload']['headshotUrl'] ?? ''));
                if ($serverAvatar !== null) {
                    $cleanAvatarUrl = $serverAvatar;
                }
            } elseif (in_array($lookup['status'], [400, 404], true)) {
                SecurityAuditService::record(
                    $request,
                    'fake_order_blocked',
                    'medium',
                    "Orderan fiktif ditolak: username Roblox @{$cleanUsername} tidak ditemukan",
                    ['username' => $cleanUsername]
                );

                return response()->json([
                    'message' => (string) ($lookup['payload']['error'] ?? "Username \"@{$cleanUsername}\" tidak ditemukan di Roblox."),
                ], 422);
            }
        }

        // 2. Anti-Fake-Order Guard: Idempotent pending reuse + max pending unpaid orders cap
        $clientIp = SecurityAuditService::resolveClientIp($request);
        $clientIpHash = SecurityAuditService::hashIp($clientIp);
        $deviceHash = AssignDeviceToken::getDeviceHash($request);
        $robux = (int) $validated['robux'];
        $cleanPromoCode = ! empty($validated['promoCode']) ? strtoupper(trim($validated['promoCode'])) : null;

        // Reuse active unpaid pending order from same actor for identical username + robux + promo (<15 min)
        $reusableOrder = Order::query()
            ->where('status', 'pending_payment')
            ->whereRaw('LOWER(roblox_username) = ?', [strtolower($cleanUsername)])
            ->where('robux', $robux)
            ->where(function ($q) use ($cleanPromoCode) {
                if ($cleanPromoCode === null) {
                    $q->whereNull('promo_code');
                } else {
                    $q->where('promo_code', $cleanPromoCode);
                }
            })
            ->where(function ($q) use ($clientIpHash, $deviceHash) {
                $q->where('client_ip_hash', $clientIpHash);
                if ($deviceHash !== null) {
                    $q->orWhere('device_hash', $deviceHash);
                }
            })
            ->where('created_at', '>=', now()->subMinutes(15))
            ->where(function ($q) {
                $q->whereNull('sumopod_status')
                    ->orWhereNotIn('sumopod_status', ['expired', 'failed', 'cancelled', 'canceled']);
            })
            ->where(function ($q) {
                $q->whereNull('sumopod_expired_at')
                    ->orWhere('sumopod_expired_at', '>', now()->addMinutes(2));
            })
            ->orderByDesc('id')
            ->first();

        if ($reusableOrder) {
            return response()->json([
                'order' => $reusableOrder->toApiArray(),
                'reused' => true,
                'gatewayConfigured' => $sumopod->isConfigured(),
                'gatewayEnv' => $sumopod->env(),
            ], 200);
        }

        // Cap active unpaid pending orders within 30 minutes per IP/device AND per target username
        $windowStart = now()->subMinutes(self::MAX_PENDING_ORDERS_WINDOW_MINUTES);
        $actorPendingCount = Order::query()
            ->where('status', 'pending_payment')
            ->where('created_at', '>=', $windowStart)
            ->where(function ($q) {
                $q->whereNull('sumopod_status')
                    ->orWhereNotIn('sumopod_status', ['expired', 'failed', 'cancelled', 'canceled']);
            })
            ->where(function ($q) use ($clientIpHash, $deviceHash) {
                $q->where('client_ip_hash', $clientIpHash);
                if ($deviceHash !== null) {
                    $q->orWhere('device_hash', $deviceHash);
                }
            })
            ->count();

        if ($actorPendingCount >= self::MAX_PENDING_ORDERS_PER_ACTOR) {
            SecurityAuditService::record(
                $request,
                'fake_order_flood',
                'high',
                "Spam orderan fiktif diblokir ({$actorPendingCount} order belum dibayar dalam 30 menit)",
                ['username' => $cleanUsername, 'pending_count' => $actorPendingCount]
            );

            return response()->json([
                'message' => 'Kamu masih memiliki beberapa pesanan yang belum dibayar. Silakan selesaikan pembayaran sebelumnya atau tunggu beberapa menit ya.',
            ], 429);
        }

        $usernamePendingCount = Order::query()
            ->where('status', 'pending_payment')
            ->where('created_at', '>=', $windowStart)
            ->whereRaw('LOWER(roblox_username) = ?', [strtolower($cleanUsername)])
            ->where(function ($q) {
                $q->whereNull('sumopod_status')
                    ->orWhereNotIn('sumopod_status', ['expired', 'failed', 'cancelled', 'canceled']);
            })
            ->count();

        if ($usernamePendingCount >= self::MAX_PENDING_ORDERS_PER_ACTOR) {
            SecurityAuditService::record(
                $request,
                'fake_order_flood',
                'high',
                "Flood order pending untuk target @{$cleanUsername} diblokir ({$usernamePendingCount}x)",
                ['username' => $cleanUsername, 'pending_count' => $usernamePendingCount]
            );

            return response()->json([
                'message' => "Akun @{$cleanUsername} masih memiliki beberapa tagihan yang belum dibayar. Selesaikan tagihan sebelumnya terlebih dahulu ya.",
            ], 429);
        }

        // 3. Authoritative server-side 3-tier + psychological charm price calculation (Via Username only)
        $subtotal = RobuxPricing::calculateUsernamePrice(
            $robux,
            (int) $setting->username_rate_per_100,
            (int) ($setting->username_mid_rate_per_100 ?: RobuxPricing::DEFAULT_MID_RATE_PER_100),
            (int) ($setting->username_bulk_rate_per_100 ?: RobuxPricing::DEFAULT_BULK_RATE_PER_100)
        );

        if ($robux > $setting->robux_stock) {
            return response()->json([
                'message' => 'Stok Robux gudang saat ini belum mencukupi untuk nominal tersebut.',
            ], 422);
        }

        // 4. Promo code validation & discount computation
        $discount = 0;
        $appliedPromo = null;
        if ($cleanPromoCode !== null) {
            $promo = PromoCode::query()
                ->where('code', $cleanPromoCode)
                ->where('is_active', true)
                ->first();

            if ($promo && $subtotal >= $promo->min_spend) {
                $discount = $promo->type === 'flat'
                    ? min((int) $promo->value, max(0, $subtotal - 1000))
                    : (int) round(($subtotal * min(80, (int) $promo->value)) / 100);
                $appliedPromo = $promo;
            }
        }

        // 5. SumoPod Managed Payment QRIS fee calculation (FREE >= 100 R$, else 0.7% + Rp 300)
        $netSubtotal = max(1000, $subtotal - $discount);
        $paymentTab = 'qris';
        $paymentChannel = 'QRIS';
        $paymentLabel = 'QRIS Otomatis (Semua Bank & E-Wallet)';
        $fee = SumoPodService::calculateFee($netSubtotal, $robux);
        $total = max(1000, $netSubtotal + $fee);

        $encryptedPassword = null;
        $encryptedBackup = null;

        $cleanNote = InputSanitizer::cleanText($validated['note'] ?? null, 500);
        $buyerEmail = strtolower(trim($validated['buyerEmail']));
        $buyerPhone = preg_replace('/[^0-9+]/', '', $validated['buyerPhone']) ?: $validated['buyerPhone'];

        $order = DB::transaction(function () use (
            $validated,
            $cleanUsername,
            $cleanDisplayName,
            $verifiedUserId,
            $cleanAvatarUrl,
            $cleanNote,
            $buyerEmail,
            $buyerPhone,
            $clientIpHash,
            $deviceHash,
            $robux,
            $subtotal,
            $discount,
            $fee,
            $total,
            $paymentTab,
            $paymentChannel,
            $paymentLabel,
            $appliedPromo,
            $encryptedPassword,
            $encryptedBackup
        ) {
            $orderCode = $this->generateOrderCode();

            if ($appliedPromo) {
                $appliedPromo->increment('used_count');
            }

            return Order::query()->create([
                'order_code' => $orderCode,
                'mode' => $validated['mode'],
                'roblox_username' => $cleanUsername,
                'roblox_display_name' => $cleanDisplayName,
                'roblox_user_id' => $verifiedUserId,
                'roblox_avatar_url' => $cleanAvatarUrl,
                'buyer_email' => $buyerEmail,
                'buyer_phone' => $buyerPhone,
                'client_ip_hash' => $clientIpHash,
                'device_hash' => $deviceHash,
                'encrypted_login_password' => $encryptedPassword,
                'encrypted_backup_code' => $encryptedBackup,
                'age_category' => $validated['ageCategory'] ?? '18+',
                'note' => $cleanNote,
                'robux' => $robux,
                'payment_tab' => $paymentTab,
                'payment_channel' => $paymentChannel,
                'payment_label' => $paymentLabel,
                'payment_provider' => 'sumopod',
                'promo_code' => $appliedPromo?->code,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'fee' => $fee,
                'total' => $total,
                'status' => 'pending_payment',
                'stock_deducted' => false,
            ]);
        });

        // 6. Create live SumoPod Managed Payment QRIS checkout when API key is configured
        if ($sumopod->isConfigured()) {
            $invoice = $sumopod->createPayment($order);

            if (! $invoice['ok']) {
                $order->delete();

                return response()->json([
                    'message' => $invoice['message'],
                ], 502);
            }

            $order->update($invoice['fields']);
            $order->refresh();
        }

        return response()->json([
            'order' => $order->toApiArray(),
            'gatewayConfigured' => $sumopod->isConfigured(),
            'gatewayEnv' => $sumopod->env(),
        ], 201);
    }

    /**
     * Privacy-safe anti-enumeration order tracking:
     * - Requires EXACT Order ID (RMBX-YYYY-XXXX) or EXACT Roblox username (>=3 chars), never wildcard LIKE.
     * - Redacts payment URL/QR & private notes when queried only by public username.
     */
    public function track(Request $request): JsonResponse
    {
        $q = ltrim(trim((string) $request->query('q', '')), '@');
        $codesRaw = trim((string) $request->query('codes', ''));

        $codes = $codesRaw !== ''
            ? array_values(array_filter(
                array_slice(explode(',', $codesRaw), 0, 25),
                fn ($c) => (bool) preg_match('/^RMBX-[A-Z0-9-]{4,24}$/i', trim($c))
            ))
            : [];

        if ($q === '' && count($codes) === 0) {
            return response()->json(['orders' => []]);
        }

        $query = Order::query()->orderByDesc('created_at');
        $isUsernameLookup = false;

        if ($q !== '') {
            if (mb_strlen($q) < 3) {
                return response()->json(['orders' => []]);
            }

            $upper = strtoupper($q);
            if (str_starts_with($upper, 'RMBX-')) {
                $query->where('order_code', $upper);
            } else {
                $isUsernameLookup = true;
                $query->whereRaw('LOWER(roblox_username) = ?', [strtolower($q)]);
            }
        } elseif (count($codes) > 0) {
            $query->whereIn('order_code', array_map(fn ($c) => strtoupper(trim($c)), $codes));
        }

        $orders = $query
            ->limit(15)
            ->get()
            ->map(function (Order $o) use ($isUsernameLookup) {
                $arr = $o->toApiArray();
                if ($isUsernameLookup) {
                    // Never leak private payment links/QR or personal notes on public username search
                    unset($arr['note']);
                    if (isset($arr['payment'])) {
                        unset($arr['payment']['paymentUrl'], $arr['payment']['paymentCode']);
                    }
                }

                return $arr;
            })
            ->values()
            ->all();

        return response()->json([
            'orders' => $orders,
        ]);
    }

    public static function transitionOrderStatus(Order $order, string $nextStatus): Order
    {
        return DB::transaction(function () use ($order, $nextStatus) {
            $fresh = Order::query()->lockForUpdate()->findOrFail($order->id);
            $fresh->status = $nextStatus;

            if ($nextStatus !== 'pending_payment' && $fresh->paid_at === null) {
                $fresh->paid_at = now();
            }

            if ($nextStatus === 'delivered') {
                if ($fresh->delivered_at === null) {
                    $fresh->delivered_at = now();
                }

                if (! $fresh->stock_deducted) {
                    $setting = StoreSetting::query()->lockForUpdate()->firstOrCreate(
                        ['id' => 1],
                        [
                            'store_open' => true,
                            'robux_stock' => 985000,
                            'username_rate_per_100' => 14700,
                        ]
                    );
                    $setting->robux_stock = max(0, (int) $setting->robux_stock - (int) $fresh->robux);
                    $setting->save();
                    $fresh->stock_deducted = true;
                }
            }

            $fresh->save();

            return $fresh;
        });
    }

    private function generateOrderCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $maxIdx = strlen($alphabet) - 1;
        $year = now()->format('Y');

        for ($i = 0; $i < 20; $i++) {
            $suffix = '';
            for ($c = 0; $c < 8; $c++) {
                $suffix .= $alphabet[random_int(0, $maxIdx)];
            }
            $code = sprintf('RMBX-%s-%s', $year, $suffix);
            if (! Order::query()->where('order_code', $code)->exists()) {
                return $code;
            }
        }

        return sprintf('RMBX-%s-%s', $year, strtoupper(bin2hex(random_bytes(5))));
    }
}
