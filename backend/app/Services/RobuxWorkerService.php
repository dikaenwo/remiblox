<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RobuxWorkerService
{
    public static function baseUrl(): string
    {
        $host = trim((string) config('services.robux_worker.host', '127.0.0.1')) ?: '127.0.0.1';
        $port = (int) config('services.robux_worker.port', 3003) ?: 3003;

        return "http://{$host}:{$port}";
    }

    private static function headers(): array
    {
        $secret = trim((string) config('services.robux_worker.secret', ''));

        return $secret !== '' ? ['X-Worker-Secret' => $secret] : [];
    }

    public static function status(bool $syncWeb = false): array
    {
        try {
            $url = self::baseUrl().'/api/status'.($syncWeb ? '?sync_web=1' : '');
            $res = Http::timeout($syncWeb ? 15 : 8)
                ->withHeaders(self::headers())
                ->get($url);

            if (! $res->successful()) {
                return [
                    'ok' => false,
                    'running' => false,
                    'error' => 'Robux Worker merespons HTTP '.$res->status(),
                ];
            }

            return (array) $res->json();
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'running' => false,
                'error' => 'Robux Worker belum aktif ('.$e->getMessage().')',
            ];
        }
    }

    public static function refreshAccount(string $name): array
    {
        try {
            $res = Http::timeout(20)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/refresh', []);

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons tidak valid'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService refresh {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function accountAction(string $name, string $action, array $extra = []): array
    {
        try {
            $res = Http::timeout(15)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/action', array_merge($extra, [
                    'action' => $action,
                ]));

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons tidak valid'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService action {$action} on {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function sendRobux(string $username, int $amount, array $options = []): array
    {
        try {
            $payload = array_merge([
                'username' => ltrim(trim($username), '@'),
                'amount' => $amount,
                'dry_run' => false,
                'auto_failover' => true,
            ], $options);

            $res = Http::timeout(45)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/robux/send', $payload);

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
        } catch (\Throwable $e) {
            Log::error('RobuxWorkerService sendRobux failed: '.$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }
    }

    /**
     * Dispatch a Robux send asynchronously (returns HTTP 202 in <100ms).
     */
    public static function sendRobuxAsync(string $username, int $amount, string $inv, ?string $callbackUrl = null, bool $dryRun = false): array
    {
        try {
            $payload = [
                'username' => ltrim(trim($username), '@'),
                'amount' => $amount,
                'inv' => $inv,
                'dry_run' => $dryRun,
                'async' => true,
                'auto_failover' => true,
                'allow_split' => true,
            ];
            if ($callbackUrl !== null && trim($callbackUrl) !== '') {
                $payload['callback_url'] = trim($callbackUrl);
            }

            $res = Http::timeout(15)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/robux/send', $payload);

            $data = (array) $res->json();
            if ($res->successful() && ($data['ok'] ?? false)) {
                return $data;
            }

            return array_merge([
                'ok' => false,
                'http_status' => $res->status(),
                'error' => $data['error'] ?? $data['message'] ?? ('Worker merespons HTTP '.$res->status()),
            ], $data);
        } catch (\Throwable $e) {
            Log::error("RobuxWorkerService sendRobuxAsync failed for {$inv}: ".$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }
    }

    public static function jobStatus(string $jobId): array
    {
        try {
            $res = Http::timeout(8)
                ->withHeaders(self::headers())
                ->get(self::baseUrl().'/api/jobs/'.rawurlencode($jobId));

            if ($res->status() === 404) {
                return ['ok' => false, 'not_found' => true, 'error' => 'Job tidak ditemukan'];
            }
            if (! $res->successful()) {
                return ['ok' => false, 'error' => 'Worker HTTP '.$res->status()];
            }

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons tidak valid'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function jobProof(string $jobId): ?string
    {
        try {
            $res = Http::timeout(10)
                ->withHeaders(self::headers())
                ->get(self::baseUrl().'/api/jobs/'.rawurlencode($jobId).'/proof');

            return $res->successful() ? $res->body() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function transactions(string $name): array
    {
        try {
            $res = Http::timeout(12)
                ->withHeaders(self::headers())
                ->get(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/transactions');

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService transactions {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }
    }

    public static function syncTransactions(string $name): array
    {
        try {
            $res = Http::timeout(20)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/transactions/sync', [
                    'source' => 'web',
                ]);

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService syncTransactions {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal sinkron riwayat transaksi Roblox: '.$e->getMessage()];
        }
    }

    public static function saveWebCookie(string $name, string $cookie, bool $force = false): array
    {
        try {
            $res = Http::timeout(20)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/cookie', [
                    'cookie' => $cookie,
                    'force' => $force,
                ]);
            $data = (array) $res->json();
            if (! $data) {
                return ['ok' => false, 'http_status' => $res->status(), 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
            }
            $data['http_status'] = $res->status();

            return $data;
        } catch (\Throwable $e) {
            // NEVER log cookie value
            Log::warning("RobuxWorkerService saveWebCookie {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'http_status' => 502, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }
    }

    public static function deleteWebCookie(string $name): array
    {
        try {
            $res = Http::timeout(12)
                ->withHeaders(self::headers())
                ->delete(self::baseUrl().'/api/emulators/'.rawurlencode($name).'/cookie');

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService deleteWebCookie {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal menghapus session cookie: '.$e->getMessage()];
        }
    }

    public static function createWebAccount(string $cookie, string $notes = '', bool $force = false): array
    {
        try {
            $res = Http::timeout(20)
                ->withHeaders(self::headers())
                ->post(self::baseUrl().'/api/web-accounts', [
                    'cookie' => $cookie,
                    'notes' => $notes,
                    'force' => $force,
                ]);
            $data = (array) $res->json();
            if (! $data) {
                return ['ok' => false, 'http_status' => $res->status(), 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
            }
            $data['http_status'] = $res->status();

            return $data;
        } catch (\Throwable $e) {
            // NEVER log cookie value
            Log::warning('RobuxWorkerService createWebAccount failed: '.$e->getMessage());

            return ['ok' => false, 'http_status' => 502, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }
    }

    public static function deleteWebAccount(string $name): array
    {
        try {
            $res = Http::timeout(12)
                ->withHeaders(self::headers())
                ->delete(self::baseUrl().'/api/web-accounts/'.rawurlencode($name));

            return (array) $res->json() ?: ['ok' => false, 'error' => 'Respons worker tidak valid (HTTP '.$res->status().')'];
        } catch (\Throwable $e) {
            Log::warning("RobuxWorkerService deleteWebAccount {$name} failed: ".$e->getMessage());

            return ['ok' => false, 'error' => 'Gagal menghapus akun Web API: '.$e->getMessage()];
        }
    }
}
