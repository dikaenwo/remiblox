<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;

    private const LOCKOUT_MINUTES = 15;

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $email = strtolower(trim($validated['email']));
        $ip = SecurityAuditService::resolveClientIp($request);
        $lockKey = 'remiblox_admin_lock:'.hash('sha256', $ip.'|'.$email);
        $failKey = 'remiblox_admin_fail:'.hash('sha256', $ip.'|'.$email);

        $lockedUntil = Cache::get($lockKey);
        if (is_int($lockedUntil) && $lockedUntil > time()) {
            $waitMin = max(1, (int) ceil(($lockedUntil - time()) / 60));
            SecurityAuditService::record(
                $request,
                'admin_bruteforce_locked',
                'high',
                "Percobaan login admin diblokir saat masa lockout ({$email})",
                ['email' => $email, 'wait_minutes' => $waitMin]
            );

            return response()->json([
                'message' => "Terlalu banyak percobaan login gagal. Akun dikunci sementara selama {$waitMin} menit.",
            ], 429);
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($validated['password'], $user->password) || ! $user->isAdmin()) {
            $attempts = (int) Cache::get($failKey, 0) + 1;
            Cache::put($failKey, $attempts, now()->addMinutes(self::LOCKOUT_MINUTES));

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                Cache::put($lockKey, time() + (self::LOCKOUT_MINUTES * 60), now()->addMinutes(self::LOCKOUT_MINUTES));
                SecurityAuditService::record(
                    $request,
                    'admin_bruteforce_locked',
                    'critical',
                    "Brute-force login admin terdeteksi ({$attempts}x gagal) — IP dikunci ".self::LOCKOUT_MINUTES.' menit',
                    ['email' => $email, 'attempts' => $attempts]
                );

                return response()->json([
                    'message' => 'Terlalu banyak percobaan gagal. Akses login dikunci sementara selama '.self::LOCKOUT_MINUTES.' menit.',
                ], 429);
            }

            SecurityAuditService::record(
                $request,
                'admin_login_failed',
                'high',
                "Login admin gagal ({$attempts}/".self::MAX_FAILED_ATTEMPTS.") untuk {$email}",
                ['email' => $email, 'attempts' => $attempts]
            );

            return response()->json([
                'message' => 'Email atau password admin salah.',
            ], 401);
        }

        Cache::forget($failKey);
        Cache::forget($lockKey);

        $remember = (bool) ($validated['remember'] ?? false);
        $expiresAt = $remember ? now()->addDays(30) : now()->addHours(12);

        // Clean up expired admin tokens & keep up to 5 active multi-device sessions (e.g. HP + Laptop)
        $user->tokens()
            ->where('name', 'remiblox-admin-panel')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->delete();

        $activeIds = $user->tokens()
            ->where('name', 'remiblox-admin-panel')
            ->orderByDesc('id')
            ->pluck('id');
        if ($activeIds->count() >= 5) {
            $toPrune = $activeIds->slice(4)->values()->all();
            if (! empty($toPrune)) {
                $user->tokens()->whereIn('id', $toPrune)->delete();
            }
        }

        $token = $user->createToken('remiblox-admin-panel', ['*'], $expiresAt)->plainTextToken;

        SecurityAuditService::record(
            $request,
            'admin_login_success',
            'info',
            "Admin berhasil masuk ({$user->email})".($remember ? ' [Ingat Saya 30 Hari]' : ''),
            ['email' => $user->email, 'remember' => $remember]
        );

        return response()->json([
            'token' => $token,
            'remember' => $remember,
            'expiresAt' => $expiresAt->toISOString(),
            'admin' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'admin' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'ok' => true,
        ]);
    }
}
