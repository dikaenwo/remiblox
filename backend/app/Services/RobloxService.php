<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class RobloxService
{
    /**
     * Lookup a Roblox user via official Roblox Users & Thumbnails APIs.
     *
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function lookupUsername(string $rawUsername): array
    {
        $clean = ltrim(trim($rawUsername), '@');

        if (! preg_match('/^[a-zA-Z0-9_]{3,20}$/', $clean)) {
            return [
                'status' => 400,
                'payload' => [
                    'found' => false,
                    'error' => 'Format username Roblox harus 3–20 karakter (huruf, angka, atau underscore _).',
                ],
            ];
        }

        $cacheKey = 'remiblox_roblox_lookup_'.strtolower($clean);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['status'], $cached['payload'])) {
            return $cached;
        }

        try {
            $userRes = Http::timeout(10)
                ->acceptJson()
                ->post('https://users.roblox.com/v1/usernames/users', [
                    'usernames' => [$clean],
                    'excludeBannedUsers' => false,
                ]);

            if ($userRes->status() === 429) {
                return [
                    'status' => 429,
                    'payload' => [
                        'found' => false,
                        'error' => 'Server Roblox sedang sibuk (rate limit). Tunggu beberapa detik lalu coba lagi ya.',
                    ],
                ];
            }

            if (! $userRes->successful()) {
                return [
                    'status' => 502,
                    'payload' => [
                        'found' => false,
                        'error' => 'Gagal menghubungi server Roblox. Silakan coba beberapa saat lagi.',
                    ],
                ];
            }

            $user = $userRes->json('data.0');
            if (! is_array($user) || empty($user['id'])) {
                $notFound = [
                    'status' => 404,
                    'payload' => [
                        'found' => false,
                        'error' => "Username \"@{$clean}\" tidak ditemukan di Roblox. Pastikan pakai Username asli (@), bukan Display Name.",
                    ],
                ];
                Cache::put($cacheKey, $notFound, now()->addSeconds(30));

                return $notFound;
            }

            $userId = (int) $user['id'];

            // Fetch headshot, full-body avatar, and profile details in parallel
            $responses = Http::pool(fn ($pool) => [
                $pool->as('headshot')->timeout(10)->acceptJson()->get(
                    "https://thumbnails.roblox.com/v1/users/avatar-headshot?userIds={$userId}&size=150x150&format=Png&isCircular=false"
                ),
                $pool->as('full')->timeout(10)->acceptJson()->get(
                    "https://thumbnails.roblox.com/v1/users/avatar?userIds={$userId}&size=352x352&format=Png&isCircular=false"
                ),
                $pool->as('detail')->timeout(10)->acceptJson()->get(
                    "https://users.roblox.com/v1/users/{$userId}"
                ),
            ]);

            $headshotUrl = '';
            if (isset($responses['headshot']) && method_exists($responses['headshot'], 'successful') && $responses['headshot']->successful()) {
                $headshotUrl = (string) ($responses['headshot']->json('data.0.imageUrl') ?? '');
            }

            $fullAvatarUrl = $headshotUrl;
            if (isset($responses['full']) && method_exists($responses['full'], 'successful') && $responses['full']->successful()) {
                $candidate = (string) ($responses['full']->json('data.0.imageUrl') ?? '');
                if ($candidate !== '') {
                    $fullAvatarUrl = $candidate;
                }
            }

            $isBanned = false;
            $createdYear = null;
            if (isset($responses['detail']) && method_exists($responses['detail'], 'successful') && $responses['detail']->successful()) {
                $isBanned = (bool) ($responses['detail']->json('isBanned') ?? false);
                $created = $responses['detail']->json('created');
                if (is_string($created) && strtotime($created) !== false) {
                    $createdYear = (int) date('Y', strtotime($created));
                }
            }

            $payload = [
                'found' => true,
                'id' => $userId,
                'username' => (string) ($user['name'] ?? $clean),
                'displayName' => (string) ($user['displayName'] ?? $user['name'] ?? $clean),
                'hasVerifiedBadge' => (bool) ($user['hasVerifiedBadge'] ?? false),
                'isBanned' => $isBanned,
                'headshotUrl' => $headshotUrl,
                'fullAvatarUrl' => $fullAvatarUrl,
            ];

            if ($createdYear !== null) {
                $payload['createdYear'] = $createdYear;
            }

            $result = [
                'status' => 200,
                'payload' => $payload,
            ];

            Cache::put($cacheKey, $result, now()->addSeconds(120));

            return $result;
        } catch (\Throwable $e) {
            return [
                'status' => 500,
                'payload' => [
                    'found' => false,
                    'error' => 'Terjadi gangguan koneksi saat mengecek akun Roblox. Coba lagi sebentar ya.',
                ],
            ];
        }
    }
}
