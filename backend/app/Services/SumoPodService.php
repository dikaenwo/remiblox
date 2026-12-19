<?php

namespace App\Services;

use App\Models\Order;
use App\Models\StoreSetting;
use App\Support\InputSanitizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SumoPodService
{
    public function env(): string
    {
        return strtolower((string) config('services.sumopod.env', 'production')) === 'sandbox'
            ? 'sandbox'
            : 'production';
    }

    public function apiKey(): string
    {
        return trim((string) config('services.sumopod.api_key', ''));
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function baseUrl(): string
    {
        return $this->env() === 'sandbox'
            ? 'https://api-pay-sandbox.sumopod.com'
            : 'https://api-pay.sumopod.com';
    }

    public function returnUrl(): string
    {
        $configured = trim((string) config('services.sumopod.return_url', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        return rtrim((string) config('app.url', 'https://remiblox.store'), '/');
    }

    /**
     * Minimum Robux quantity to unlock FREE admin fee (0 Rp, absorbed by REMIBLOX).
     */
    public const FREE_FEE_MIN_ROBUX = 100;

    /**
     * SumoPod Managed Payment QRIS fee: Rp 0 (GRATIS) for >= 100 Robux,
     * otherwise 0.7% + Rp 300 for small micro-orders (< 100 Robux).
     */
    public static function calculateFee(int $netSubtotal, int $robux = 0): int
    {
        if ($netSubtotal <= 0 || $robux >= self::FREE_FEE_MIN_ROBUX) {
            return 0;
        }

        return (int) round($netSubtotal * 0.007) + 300;
    }

    /**
     * Create a Managed Payment QRIS checkout via POST /api/v1/payments.
     *
     * @return array{ok: bool, message: string, fields: array<string, mixed>, raw?: mixed}
     */
    public function createPayment(Order $order): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'message' => 'SumoPod API Key belum dikonfigurasi di backend/.env.',
                'fields' => [],
            ];
        }

        $returnBase = $this->returnUrl();
        $encodedOrder = urlencode($order->order_code);

        $payload = [
            'order_id' => $order->order_code,
            'amount' => (int) $order->total,
            'currency' => 'IDR',
            'payment_method_type_code' => 'QRIS',
            'success_return_url' => "{$returnBase}/?order={$encodedOrder}&payment=success",
            'cancel_return_url' => "{$returnBase}/?order={$encodedOrder}&payment=cancel",
        ];

        try {
            $response = Http::timeout(20)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Api-Key' => $this->apiKey(),
                ])
                ->post($this->baseUrl().'/api/v1/payments', $payload);

            $body = $response->json();
            if (! is_array($body)) {
                $body = [];
            }

            if (! $response->successful()) {
                $errMsg = $body['message']
                    ?? $body['error']
                    ?? ('Gagal membuat tagihan QRIS SumoPod (HTTP '.$response->status().').');

                Log::warning('SumoPod createPayment failed', [
                    'order' => $order->order_code,
                    'status' => $response->status(),
                    'body' => $body,
                ]);

                return [
                    'ok' => false,
                    'message' => (string) $errMsg,
                    'fields' => [],
                    'raw' => $body,
                ];
            }

            $data = (isset($body['data']) && is_array($body['data'])) ? $body['data'] : $body;

            $paymentId = isset($data['payment_id']) ? (string) $data['payment_id'] : (isset($data['id']) ? (string) $data['id'] : null);
            $paymentUrl = isset($data['payment_link_url']) ? (string) $data['payment_link_url'] : (isset($data['payment_url']) ? (string) $data['payment_url'] : null);
            $paymentCode = isset($data['payment_code']) && trim((string) $data['payment_code']) !== ''
                ? trim((string) $data['payment_code'])
                : null;
            if ($paymentCode === null && $paymentUrl !== null) {
                $paymentCode = $this->extractInlineQrSvgDataUri($paymentUrl);
            }
            $status = isset($data['status']) ? strtolower((string) $data['status']) : 'pending';
            $fee = isset($data['fee']) ? (int) $data['fee'] : null;
            $netAmount = isset($data['net_amount']) ? (int) $data['net_amount'] : null;

            $expiredAt = null;
            if (! empty($data['expires_at'])) {
                try {
                    $expiredAt = Carbon::parse((string) $data['expires_at']);
                } catch (\Throwable) {
                    $expiredAt = now()->addHours(24);
                }
            } else {
                $expiredAt = now()->addHours(24);
            }

            return [
                'ok' => true,
                'message' => 'Tagihan QRIS SumoPod berhasil dibuat.',
                'fields' => [
                    'payment_provider' => 'sumopod',
                    'sumopod_payment_id' => $paymentId,
                    'sumopod_payment_url' => $paymentUrl,
                    'sumopod_payment_code' => $paymentCode,
                    'sumopod_status' => $status,
                    'sumopod_fee' => $fee,
                    'sumopod_net_amount' => $netAmount,
                    'sumopod_expired_at' => $expiredAt,
                    'sumopod_raw_response' => $body,
                ],
                'raw' => $body,
            ];
        } catch (\Throwable $e) {
            Log::error('SumoPod createPayment exception', [
                'order' => $order->order_code,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'message' => 'Tidak dapat terhubung ke server SumoPod: '.$e->getMessage(),
                'fields' => [],
            ];
        }
    }

    /**
     * Fetch the SumoPod hosted QRIS checkout page and safely extract ONLY the whitelisted
     * vector QRIS paths from `<svg id="qrcode">` into a standalone white-framed SVG data URI,
     * so buyers can scan or download the QRIS directly inside remiblox.store without opening a new tab.
     */
    public function extractInlineQrSvgDataUri(?string $paymentUrl): ?string
    {
        if (! InputSanitizer::isAllowedSumopodCheckoutUrl($paymentUrl)) {
            return null;
        }

        try {
            $res = Http::timeout(8)
                ->withOptions([
                    'allow_redirects' => [
                        'max' => 3,
                        'strict' => true,
                        'protocols' => ['https'],
                        'on_redirect' => function ($request, $response, $uri): void {
                            if (! InputSanitizer::isAllowedSumopodCheckoutUrl((string) $uri)) {
                                throw new \RuntimeException('Blocked redirect to non-allowlisted checkout host.');
                            }
                        },
                    ],
                ])
                ->withHeaders([
                    'Accept' => 'text/html,application/xhtml+xml',
                    'User-Agent' => 'Mozilla/5.0 (compatible; RemiBloxCheckout/1.0)',
                ])
                ->get((string) $paymentUrl);

            if (! $res->successful()) {
                return null;
            }

            $html = (string) $res->body();
            if (! preg_match('/<svg\b([^>]*\bid=["\']qrcode["\'][^>]*)>(.*?)<\/svg>/is', $html, $svgMatch)) {
                return null;
            }

            $svgAttrs = $svgMatch[1];
            $svgInner = $svgMatch[2];

            $vbW = 61;
            $vbH = 61;
            if (preg_match('/viewBox=["\']\s*0\s+0\s+(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)\s*["\']/i', $svgAttrs, $vb)) {
                $vbW = max(21, min(512, (int) ceil((float) $vb[1])));
                $vbH = max(21, min(512, (int) ceil((float) $vb[2])));
            }

            if (! preg_match_all('/<path\b([^>]*)>/i', $svgInner, $pathMatches)) {
                return null;
            }

            $cleanPaths = [];
            $hasDarkPath = false;
            foreach ($pathMatches[1] as $attrs) {
                if (! preg_match('/\bd=["\']([^"\']+)["\']/i', $attrs, $dMatch)) {
                    continue;
                }
                $dVal = trim($dMatch[1]);
                // Strict allowlist: SVG path commands, digits, dots, spaces, minus only
                if ($dVal === '' || ! preg_match('/^[0-9MmLlHhVvZz.\s\-]+$/', $dVal)) {
                    continue;
                }

                $fill = '#000000';
                if (preg_match('/\bfill=["\'](#[0-9A-Fa-f]{3,8})["\']/i', $attrs, $fMatch)) {
                    $fill = strtoupper($fMatch[1]);
                }

                // Skip redundant all-white module layer since our outer rect provides crisp white background
                if (in_array($fill, ['#FFF', '#FFFFFF'], true)) {
                    continue;
                }

                $hasDarkPath = true;
                $cleanPaths[] = sprintf('<path d="%s" fill="%s"/>', $dVal, $fill);
            }

            if (! $hasDarkPath || empty($cleanPaths)) {
                return null;
            }

            $pad = 4;
            $fullW = $vbW + ($pad * 2);
            $fullH = $vbH + ($pad * 2);
            $svg = sprintf(
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="%d %d %d %d" width="512" height="512" shape-rendering="crispEdges"><rect x="%d" y="%d" width="%d" height="%d" fill="#FFFFFF"/>%s</svg>',
                -$pad,
                -$pad,
                $fullW,
                $fullH,
                -$pad,
                -$pad,
                $fullW,
                $fullH,
                implode('', $cleanPaths)
            );

            return 'data:image/svg+xml;base64,'.base64_encode($svg);
        } catch (\Throwable $e) {
            Log::info('SumoPod inline QR extraction skipped', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Verify incoming SumoPod webhook using either:
     * 1. X-Webhook-Token header (whtok_...)
     * 2. Svix signature headers (svix-id, svix-timestamp, svix-signature) against whsec_...
     *
     * @return array{ok: bool, status: int, method?: string, message?: string}
     */
    public function verifyWebhook(Request $request): array
    {
        $setting = StoreSetting::current();
        $expectedToken = $setting->decryptedSumopodWebhookToken();
        $expectedSecret = $setting->decryptedSumopodWebhookSecret();

        if ($expectedToken === '' && $expectedSecret === '') {
            return [
                'ok' => false,
                'status' => 503,
                'message' => 'Webhook Token / Signing Secret SumoPod belum dikonfigurasi.',
            ];
        }

        // Method 1: X-Webhook-Token direct constant-time match
        $headerToken = trim((string) $request->header('X-Webhook-Token', ''));
        if ($expectedToken !== '' && $headerToken !== '' && hash_equals($expectedToken, $headerToken)) {
            return ['ok' => true, 'status' => 200, 'method' => 'token'];
        }

        // Method 2: Svix HMAC-SHA256 signature verification
        $svixId = trim((string) $request->header('svix-id', ''));
        $svixTimestamp = trim((string) $request->header('svix-timestamp', ''));
        $svixSignature = trim((string) $request->header('svix-signature', ''));

        if ($expectedSecret !== '' && $svixId !== '' && $svixTimestamp !== '' && $svixSignature !== '') {
            if (! ctype_digit($svixTimestamp) || abs(time() - (int) $svixTimestamp) > 300) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'message' => 'Timestamp webhook Svix kedaluwarsa atau tidak valid.',
                ];
            }

            $secretRaw = str_starts_with($expectedSecret, 'whsec_')
                ? substr($expectedSecret, 6)
                : $expectedSecret;
            $keyBytes = base64_decode($secretRaw, true);
            if ($keyBytes === false || $keyBytes === '') {
                $keyBytes = $expectedSecret;
            }

            $rawBody = (string) $request->getContent();
            $signedContent = "{$svixId}.{$svixTimestamp}.{$rawBody}";
            $computedSig = base64_encode(hash_hmac('sha256', $signedContent, $keyBytes, true));

            foreach (preg_split('/\s+/', $svixSignature) ?: [] as $candidate) {
                $parts = explode(',', trim($candidate), 2);
                if (count($parts) === 2 && $parts[0] === 'v1' && hash_equals($computedSig, $parts[1])) {
                    $replayKey = 'remiblox_svix_seen:'.hash('sha256', $svixId);
                    if (! Cache::add($replayKey, 1, now()->addMinutes(10))) {
                        return [
                            'ok' => false,
                            'status' => 409,
                            'replayed' => true,
                            'message' => 'Webhook Svix duplikat/replay terdeteksi dan ditolak.',
                        ];
                    }

                    return ['ok' => true, 'status' => 200, 'method' => 'svix', 'svix_id' => $svixId];
                }
            }
        }

        return [
            'ok' => false,
            'status' => 403,
            'message' => 'Signature atau X-Webhook-Token SumoPod tidak valid.',
        ];
    }

    public function webhookConfigStatus(): array
    {
        $setting = StoreSetting::current();

        return [
            'provider' => 'sumopod',
            'env' => $this->env(),
            'apiKeyConfigured' => $this->isConfigured(),
            'webhookTokenConfigured' => $setting->decryptedSumopodWebhookToken() !== '',
            'webhookSecretConfigured' => $setting->decryptedSumopodWebhookSecret() !== '',
            'webhookUrl' => rtrim((string) config('app.url', 'https://remiblox.store'), '/').'/api/payments/sumopod/webhook',
        ];
    }
}
