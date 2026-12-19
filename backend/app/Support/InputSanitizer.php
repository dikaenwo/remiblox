<?php

namespace App\Support;

class InputSanitizer
{
    /**
     * Strip HTML tags, null bytes, and invisible control characters to neutralize stored XSS payloads.
     */
    public static function cleanText(?string $value, int $maxLength = 500): ?string
    {
        if ($value === null) {
            return null;
        }

        // Remove HTML/script tags and ASCII control characters (except standard newline/space)
        $clean = strip_tags($value);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? '';
        $clean = trim($clean);

        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, $maxLength);
    }

    /**
     * Allow ONLY official Roblox HTTPS avatar CDN URLs (prevents tracking pixels, SSRF, and javascript: injection).
     */
    public static function sanitizeRobloxAvatarUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return null;
        }

        $allowed = $host === 'tr.rbxcdn.com'
            || $host === 'thumbnails.roblox.com'
            || (bool) preg_match('/^t[0-9]\.rbxcdn\.com$/', $host);

        return $allowed ? mb_substr($trimmed, 0, 1000) : null;
    }

    /**
     * Validate HTTPS host allowlist for SumoPod / Pymnt hosted checkout pages (SSRF protection).
     */
    public static function isAllowedSumopodCheckoutUrl(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return false;
        }

        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return $host === 'checkout.pymnt.app'
            || str_ends_with($host, '.pymnt.app')
            || str_ends_with($host, '.sumopod.com');
    }
}
