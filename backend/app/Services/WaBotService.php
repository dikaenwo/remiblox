<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP bridge between REMIBLOX Laravel API and isolated remiblox-wa-bot (127.0.0.1:3004).
 * Always non-blocking and fault-tolerant: WA outages never break checkout or Robux fulfillment.
 */
class WaBotService
{
    public static function isEnabled(): bool
    {
        return (bool) config('services.wa_bot.enabled', false);
    }

    private static function baseUrl(): string
    {
        $host = trim((string) config('services.wa_bot.host', '127.0.0.1')) ?: '127.0.0.1';
        $port = (int) config('services.wa_bot.port', 3004);

        return "http://{$host}:{$port}";
    }

    /**
     * @return array<string, string>
     */
    private static function headers(): array
    {
        $headers = ['Accept' => 'application/json'];
        $secret = trim((string) config('services.wa_bot.secret', ''));
        if ($secret !== '') {
            $headers['X-Bot-Secret'] = $secret;
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        try {
            $res = Http::timeout(5)
                ->withHeaders(self::headers())
                ->get(self::baseUrl().'/api/status');

            $json = $res->json();
            if ($res->successful() && is_array($json)) {
                return array_merge(['reachable' => true], $json);
            }

            return [
                'ok' => false,
                'reachable' => false,
                'connected' => false,
                'error' => is_array($json) ? ($json['error'] ?? "HTTP {$res->status()}") : "HTTP {$res->status()}",
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'reachable' => false,
                'connected' => false,
                'error' => 'Bot WA belum aktif di server (port '.config('services.wa_bot.port', 3004).').',
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function requestPairingCode(string $phone): array
    {
        return self::postJson('/api/pairing-code', ['phone' => $phone], 15);
    }

    /**
     * @param  array<int, string>  $numbers
     * @return array<string, mixed>
     */
    public static function updateAdminNumbers(array $numbers): array
    {
        try {
            $res = Http::timeout(8)
                ->withHeaders(self::headers())
                ->put(self::baseUrl().'/api/admin-numbers', ['numbers' => $numbers]);

            $json = $res->json();

            return is_array($json)
                ? array_merge(['http_status' => $res->status()], $json)
                : ['ok' => false, 'http_status' => $res->status(), 'error' => 'Respons bot tidak valid.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'http_status' => 503, 'error' => 'Gagal menghubungi Bot WA: '.$e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function reconnect(): array
    {
        return self::postJson('/api/reconnect', [], 8);
    }

    /**
     * @return array<string, mixed>
     */
    public static function logout(): array
    {
        return self::postJson('/api/logout', [], 10);
    }

    /**
     * @return array<string, mixed>
     */
    public static function sendTestMessage(?string $phone = null): array
    {
        $payload = [];
        if ($phone !== null && trim($phone) !== '') {
            $payload['phone'] = trim($phone);
        }

        return self::postJson('/api/test-message', $payload, 15);
    }

    /**
     * Send deduplicated WhatsApp order notification (paid / delivered / worker_failed).
     */
    public static function notifyOrder(Order $order, string $event, ?string $errorReason = null): void
    {
        if (! self::isEnabled()) {
            return;
        }

        // Prevent duplicate notifications on repeated webhook callbacks or status refreshes
        $dedupeKey = "remiblox_wa_notif:{$order->order_code}:{$event}";
        if (! Cache::add($dedupeKey, true, now()->addHours(12))) {
            return;
        }

        $payload = [
            'event' => $event,
            'orderCode' => $order->order_code,
            'username' => $order->roblox_username,
            'robux' => (int) $order->robux,
            'total' => (int) $order->total,
            'paymentLabel' => $order->payment_label ?: 'QRIS Otomatis',
            'buyerPhone' => (string) ($order->buyer_phone ?? ''),
            'buyerEmail' => (string) ($order->buyer_email ?? ''),
        ];

        // Tell the bot when a paid order will NOT be auto-sent, so admin is alerted to send it manually
        if ($event === 'paid') {
            $manualReason = null;
            if ($order->age_category === 'under18') {
                $manualReason = 'under18';
            } elseif (! RobuxAutoFulfillmentService::isEnabled()) {
                $manualReason = 'paused';
            }
            $payload['manualDelivery'] = $manualReason !== null;
            $payload['manualReason'] = $manualReason;
        }

        if ($errorReason !== null && trim($errorReason) !== '') {
            $payload['errorReason'] = mb_substr(trim($errorReason), 0, 260);
        }

        // Attach saved REMIBLOX proof PNG certificate when delivering completion notice to buyer
        if ($event === 'delivered' && ! empty($order->proof_image)) {
            $proofFilename = basename((string) $order->proof_image);
            if (preg_match('/^[A-Za-z0-9._-]+\.(png|jpg|jpeg|webp)$/i', $proofFilename)) {
                $localProofPath = storage_path('app/public/proofs/'.$proofFilename);
                if (is_file($localProofPath) && filesize($localProofPath) > 100 && filesize($localProofPath) <= 3 * 1024 * 1024) {
                    $raw = @file_get_contents($localProofPath);
                    if ($raw !== false) {
                        $payload['proofBase64'] = base64_encode($raw);
                    }
                }
            }
        }

        try {
            $res = Http::timeout(6)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/notify-order', $payload);

            if (! $res->successful()) {
                Log::warning("WaBotService: notifyOrder({$event}) HTTP {$res->status()} for {$order->order_code}");
            }
        } catch (\Throwable $e) {
            Log::warning("WaBotService: notifyOrder({$event}) error for {$order->order_code}: {$e->getMessage()}");
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function postJson(string $path, array $payload, int $timeout = 10): array
    {
        try {
            $res = Http::timeout($timeout)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().$path, $payload);

            $json = $res->json();

            return is_array($json)
                ? array_merge(['http_status' => $res->status()], $json)
                : ['ok' => false, 'http_status' => $res->status(), 'error' => 'Respons bot tidak valid.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'http_status' => 503, 'error' => 'Gagal menghubungi Bot WA: '.$e->getMessage()];
        }
    }
}
