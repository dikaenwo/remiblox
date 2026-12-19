<?php

namespace App\Services;

use App\Models\DailyUniqueVisit;
use App\Models\SiteVisitor;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VisitorAnalyticsService
{
    private const TIMEZONE = 'Asia/Makassar';

    /**
     * Known automated crawlers / bots / link-preview scrapers that should not inflate human counts.
     */
    private const BOT_PATTERNS = [
        'bot',
        'crawl',
        'spider',
        'slurp',
        'curl/',
        'wget/',
        'python-requests',
        'python-urllib',
        'go-http-client',
        'facebookexternalhit',
        'whatsapp',
        'telegrambot',
        'discordbot',
        'lighthouse',
        'pagespeed',
        'uptimerobot',
        'pingdom',
        'bingpreview',
        'yandex',
        'baiduspider',
        'semrush',
        'ahrefs',
        'mj12bot',
        'petalbot',
        'bytespider',
        'gptbot',
        'claudebot',
        'headlesschrome',
    ];

    /**
     * Record a unique storefront visit with dual-layer deduplication:
     * 1) Persistent browser visitor token (survives IP changes & refreshes)
     * 2) HMAC(real IP + User-Agent) 24h fallback (prevents Incognito/storage-cleared refresh spam)
     * 3) DB unique(visit_date, visitor_id) constraint for daily unique guarantees.
     */
    public function recordVisit(
        Request $request,
        ?string $visitorToken = null,
        ?string $path = '/',
        ?string $referrer = null
    ): array {
        $cleanPath = $this->sanitizePath($path);

        // Never count admin panel or API traffic as storefront visitors
        if (str_starts_with($cleanPath, '/admin') || str_starts_with($cleanPath, '/api')) {
            return ['counted' => false, 'isNewAllTime' => false, 'isNewToday' => false, 'reason' => 'excluded_path'];
        }

        $userAgent = trim((string) $request->userAgent());
        if ($this->isBotUserAgent($userAgent)) {
            return ['counted' => false, 'isNewAllTime' => false, 'isNewToday' => false, 'reason' => 'bot_ignored'];
        }

        $clientIp = $this->resolveClientIp($request);
        $secret = (string) (config('app.key') ?: 'remiblox-visitor-analytics');
        $normalizedUa = strtolower(mb_substr($userAgent, 0, 255));
        $ipUaHash = hash_hmac('sha256', "ipua|{$clientIp}|{$normalizedUa}", $secret);

        $cleanToken = $this->sanitizeVisitorToken($visitorToken);
        $visitorHash = $cleanToken !== null
            ? hash_hmac('sha256', "vid|{$cleanToken}", $secret)
            : $ipUaHash;

        $now = now();
        $todayDate = Carbon::now(self::TIMEZONE)->toDateString();
        $deviceType = $this->detectDeviceType($normalizedUa);
        $referrerHost = $this->extractReferrerHost($referrer, $request->getHost());

        // Step 1: Match by persistent visitor hash
        $visitor = SiteVisitor::query()
            ->where('visitor_hash', $visitorHash)
            ->first();

        // Step 2: If no token match, check same IP+UA seen within last 24h (anti-incognito refresh spam)
        if (! $visitor) {
            $visitor = SiteVisitor::query()
                ->where('ip_ua_hash', $ipUaHash)
                ->where('last_seen_at', '>=', $now->copy()->subHours(24))
                ->orderByDesc('last_seen_at')
                ->first();
        }

        $isNewAllTime = false;
        $isNewToday = false;

        if (! $visitor) {
            try {
                $visitor = SiteVisitor::query()->create([
                    'visitor_hash' => $visitorHash,
                    'ip_ua_hash' => $ipUaHash,
                    'first_path' => $cleanPath,
                    'last_path' => $cleanPath,
                    'referrer_host' => $referrerHost,
                    'device_type' => $deviceType,
                    'visit_days' => 1,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                ]);
                $isNewAllTime = true;
            } catch (QueryException) {
                // Concurrent first-hit race condition: fetch the already-created row
                $visitor = SiteVisitor::query()
                    ->where('visitor_hash', $visitorHash)
                    ->first();
            }
        }

        if (! $visitor) {
            return ['counted' => false, 'isNewAllTime' => false, 'isNewToday' => false];
        }

        // Update presence timestamp & latest path
        if (! $isNewAllTime) {
            $visitor->last_seen_at = $now;
            $visitor->last_path = $cleanPath;
            $visitor->ip_ua_hash = $ipUaHash;
            $visitor->save();
        }

        // Record today's unique visit (DB unique constraint guarantees 1 per visitor per day)
        $inserted = DB::table('daily_unique_visits')->insertOrIgnore([
            'visit_date' => $todayDate,
            'visitor_id' => $visitor->id,
            'first_path' => $cleanPath,
            'created_at' => $now,
        ]);

        if ($inserted > 0) {
            $isNewToday = true;
            if (! $isNewAllTime) {
                $visitor->increment('visit_days');
            }
        }

        return [
            'counted' => $isNewAllTime || $isNewToday,
            'isNewAllTime' => $isNewAllTime,
            'isNewToday' => $isNewToday,
        ];
    }

    public function getAdminSummary(int $totalOrders = 0): array
    {
        $nowWita = Carbon::now(self::TIMEZONE);
        $todayDate = $nowWita->toDateString();
        $yesterdayDate = $nowWita->copy()->subDay()->toDateString();
        $sevenDaysAgoDate = $nowWita->copy()->subDays(6)->toDateString();

        $totalUniqueVisitors = (int) SiteVisitor::query()->count();
        $todayUniqueVisitors = (int) DailyUniqueVisit::query()
            ->where('visit_date', $todayDate)
            ->count();
        $yesterdayUniqueVisitors = (int) DailyUniqueVisit::query()
            ->where('visit_date', $yesterdayDate)
            ->count();
        $last7DaysUniqueVisitors = (int) DailyUniqueVisit::query()
            ->where('visit_date', '>=', $sevenDaysAgoDate)
            ->distinct('visitor_id')
            ->count('visitor_id');
        $activeNow = (int) SiteVisitor::query()
            ->where('last_seen_at', '>=', now()->subMinutes(5))
            ->count();

        // 7-day unique visitors per calendar day (WITA)
        $dailyCounts = DailyUniqueVisit::query()
            ->where('visit_date', '>=', $sevenDaysAgoDate)
            ->select(['visit_date', DB::raw('COUNT(*) as cnt')])
            ->groupBy('visit_date')
            ->pluck('cnt', 'visit_date');

        $dayNames = [
            0 => 'Min',
            1 => 'Sen',
            2 => 'Sel',
            3 => 'Rab',
            4 => 'Kam',
            5 => 'Jum',
            6 => 'Sab',
        ];

        $dailyChart = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = $nowWita->copy()->subDays($i);
            $dateKey = $date->toDateString();
            $dailyChart[] = [
                'day' => $i === 0 ? 'Hari Ini' : ($dayNames[(int) $date->dayOfWeek] ?? $date->format('D')),
                'date' => $dateKey,
                'visitors' => (int) ($dailyCounts->get($dateKey) ?? 0),
            ];
        }

        // Device breakdown
        $deviceCounts = SiteVisitor::query()
            ->select(['device_type', DB::raw('COUNT(*) as cnt')])
            ->groupBy('device_type')
            ->pluck('cnt', 'device_type');

        $devices = [
            'mobile' => (int) ($deviceCounts->get('mobile') ?? 0),
            'desktop' => (int) ($deviceCounts->get('desktop') ?? 0),
            'tablet' => (int) ($deviceCounts->get('tablet') ?? 0),
        ];

        // Top referral sources
        $topSources = SiteVisitor::query()
            ->select([
                DB::raw("COALESCE(NULLIF(referrer_host, ''), 'Direct') as source"),
                DB::raw('COUNT(*) as visitors'),
            ])
            ->groupBy('source')
            ->orderByDesc('visitors')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'source' => (string) $row->source,
                'visitors' => (int) $row->visitors,
            ])
            ->values()
            ->all();

        $conversionRate = $totalUniqueVisitors > 0
            ? round(($totalOrders / $totalUniqueVisitors) * 100, 1)
            : 0.0;

        return [
            'totalUniqueVisitors' => $totalUniqueVisitors,
            'todayUniqueVisitors' => $todayUniqueVisitors,
            'yesterdayUniqueVisitors' => $yesterdayUniqueVisitors,
            'last7DaysUniqueVisitors' => $last7DaysUniqueVisitors,
            'activeNow' => $activeNow,
            'conversionRate' => $conversionRate,
            'dailyChart' => $dailyChart,
            'devices' => $devices,
            'topSources' => $topSources,
        ];
    }

    private function resolveClientIp(Request $request): string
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

    private function sanitizeVisitorToken(?string $token): ?string
    {
        if (! is_string($token)) {
            return null;
        }
        $clean = trim($token);
        if (strlen($clean) < 16 || strlen($clean) > 80) {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $clean)) {
            return null;
        }

        return $clean;
    }

    private function sanitizePath(?string $path): string
    {
        $raw = trim((string) ($path ?? '/'));
        if ($raw === '' || ! str_starts_with($raw, '/')) {
            $raw = '/'.ltrim($raw, '/');
        }
        $parsedPath = parse_url($raw, PHP_URL_PATH);
        $clean = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';

        return mb_substr(strtolower($clean), 0, 120);
    }

    private function extractReferrerHost(?string $referrer, ?string $ownHost): string
    {
        if (! is_string($referrer) || trim($referrer) === '') {
            return 'Direct';
        }
        $host = parse_url(trim($referrer), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return 'Direct';
        }
        $host = strtolower(preg_replace('/^www\./i', '', $host) ?? $host);
        $own = strtolower(preg_replace('/^www\./i', '', (string) $ownHost) ?? '');

        if ($host === '' || ($own !== '' && ($host === $own || str_ends_with($host, '.'.$own)))) {
            return 'Direct';
        }

        return mb_substr($host, 0, 120);
    }

    private function detectDeviceType(string $normalizedUa): string
    {
        if (str_contains($normalizedUa, 'ipad') || str_contains($normalizedUa, 'tablet')) {
            return 'tablet';
        }
        if (
            str_contains($normalizedUa, 'mobile')
            || str_contains($normalizedUa, 'android')
            || str_contains($normalizedUa, 'iphone')
            || str_contains($normalizedUa, 'ipod')
        ) {
            return 'mobile';
        }

        return 'desktop';
    }

    private function isBotUserAgent(string $userAgent): bool
    {
        $lower = strtolower($userAgent);
        foreach (self::BOT_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
