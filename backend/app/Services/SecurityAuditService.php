<?php

namespace App\Services;

use App\Models\SecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SecurityAuditService
{
    public static function resolveClientIp(Request $request): string
    {
        $cfIp = trim((string) $request->header('CF-Connecting-IP', ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
            return $cfIp;
        }

        $realIp = trim((string) $request->header('X-Real-IP', ''));
        if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP)) {
            return $realIp;
        }

        $forwarded = trim((string) $request->header('X-Forwarded-For', ''));
        if ($forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0] ?? '');
            if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }

        return (string) ($request->ip() ?: '0.0.0.0');
    }

    public static function hashIp(string $ip): string
    {
        $secret = (string) (config('app.key') ?: 'remiblox-ip-secret');

        return hash_hmac('sha256', 'ip|'.$ip, $secret);
    }

    /**
     * Persist a structured security/intrusion event for Admin Console visibility.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        Request $request,
        string $eventType,
        string $severity,
        string $summary,
        array $meta = []
    ): void {
        try {
            $ip = self::resolveClientIp($request);
            $country = strtoupper(trim((string) $request->header('CF-IPCountry', '')));
            if (! preg_match('/^[A-Z]{2}$/', $country)) {
                $country = null;
            }

            $path = '/'.ltrim((string) $request->path(), '/');

            SecurityEvent::query()->create([
                'event_type' => mb_substr($eventType, 0, 64),
                'severity' => in_array($severity, ['info', 'low', 'medium', 'high', 'critical'], true) ? $severity : 'medium',
                'ip_address' => mb_substr($ip, 0, 64),
                'country' => $country,
                'path' => mb_substr($path, 0, 180),
                'user_agent' => mb_substr(trim((string) $request->userAgent()), 0, 255) ?: null,
                'summary' => mb_substr($summary, 0, 255),
                'meta' => $meta ?: null,
                'created_at' => now(),
            ]);

            if (in_array($severity, ['high', 'critical'], true)) {
                Log::warning("SecurityAudit [{$eventType}]: {$summary}", array_merge($meta, [
                    'ip' => $ip,
                    'country' => $country,
                    'path' => $path,
                ]));
            }
        } catch (\Throwable $e) {
            Log::error('SecurityAuditService failed to persist event', [
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function getAdminSummary(): array
    {
        $since24h = now()->subHours(24);
        $since7d = now()->subDays(7);

        $blockedTypes = [
            'webhook_spoof',
            'worker_webhook_spoof',
            'webhook_amount_mismatch',
            'webhook_payment_id_mismatch',
            'webhook_replay',
            'fake_order_blocked',
            'fake_order_flood',
            'admin_login_failed',
            'admin_bruteforce_locked',
        ];

        $blocked24h = (int) SecurityEvent::query()
            ->whereIn('event_type', $blockedTypes)
            ->where('created_at', '>=', $since24h)
            ->count();

        $blocked7d = (int) SecurityEvent::query()
            ->whereIn('event_type', $blockedTypes)
            ->where('created_at', '>=', $since7d)
            ->count();

        $highSeverity7d = (int) SecurityEvent::query()
            ->whereIn('severity', ['high', 'critical'])
            ->where('created_at', '>=', $since7d)
            ->count();

        $byType = SecurityEvent::query()
            ->where('created_at', '>=', $since7d)
            ->select(['event_type', DB::raw('COUNT(*) as cnt')])
            ->groupBy('event_type')
            ->orderByDesc('cnt')
            ->pluck('cnt', 'event_type')
            ->map(fn ($v) => (int) $v)
            ->all();

        $recentEvents = SecurityEvent::query()
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (SecurityEvent $ev) => $ev->toAdminArray())
            ->values()
            ->all();

        return [
            'blocked24h' => $blocked24h,
            'blocked7d' => $blocked7d,
            'highSeverity7d' => $highSeverity7d,
            'byType' => $byType,
            'recentEvents' => $recentEvents,
            'protections' => [
                'cloudflareOriginLock' => true,
                'nginxBotWaf' => true,
                'adminGeoIndonesia' => true,
                'antiFakeOrderGuard' => true,
                'webhookReplayAndAmountGuard' => true,
                'adminBruteforceLockout' => true,
            ],
        ];
    }
}
