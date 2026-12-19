<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Review;
use App\Models\StoreSetting;
use App\Services\RobloxService;
use App\Services\SumoPodService;
use App\Services\VisitorAnalyticsService;
use App\Support\InputSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreController extends Controller
{
    public function bootstrap(SumoPodService $sumopod): JsonResponse
    {
        $deliveredRobux = (int) Order::query()->where('status', 'delivered')->sum('robux');
        $completedOrders = (int) Order::query()->where('status', 'delivered')->count();
        $totalOrders = (int) Order::query()->count();
        $uniqueBuyers = (int) Order::query()
            ->where('status', 'delivered')
            ->distinct('roblox_username')
            ->count('roblox_username');

        $palette = ['#D97706', '#B45309', '#F59E0B', '#059669', '#0284C7', '#7C3AED', '#E11D48'];
        $topBuyers = Order::query()
            ->where('status', 'delivered')
            ->select([
                'roblox_username',
                DB::raw('COUNT(*) as total_orders'),
                DB::raw('SUM(robux) as total_robux'),
                DB::raw('MAX(roblox_avatar_url) as avatar_url'),
            ])
            ->groupBy('roblox_username')
            ->orderByDesc('total_robux')
            ->limit(10)
            ->get()
            ->values()
            ->map(function ($row, int $idx) use ($palette) {
                return [
                    'rank' => $idx + 1,
                    'name' => $row->roblox_username,
                    'orders' => (int) $row->total_orders,
                    'robux' => (int) $row->total_robux,
                    'avatarUrl' => $row->avatar_url ?: null,
                    'avatarBg' => $palette[$idx % count($palette)],
                ];
            })
            ->all();

        $reviewModels = Review::query()
            ->where('is_visible', true)
            ->orderByDesc('id')
            ->limit(24)
            ->get();

        $reviewOrderCodes = $reviewModels->pluck('order_code')->filter()->unique()->values()->all();
        $avatarByOrderCode = count($reviewOrderCodes) > 0
            ? Order::query()
                ->whereIn('order_code', $reviewOrderCodes)
                ->pluck('roblox_avatar_url', 'order_code')
            : collect();

        $reviews = $reviewModels
            ->map(fn (Review $r) => $r->toApiArray($r->order_code ? $avatarByOrderCode->get($r->order_code) : null))
            ->values()
            ->all();

        $avgRating = count($reviews) > 0
            ? round(collect($reviews)->avg('rating'), 1)
            : null;

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
            'reviews' => $reviews,
            'topBuyers' => $topBuyers,
            'stats' => [
                'totalRobuxSold' => $deliveredRobux,
                'completedOrders' => $completedOrders,
                'totalOrders' => $totalOrders,
                'uniqueBuyers' => $uniqueBuyers,
                'averageRating' => $avgRating,
                'reviewCount' => count($reviews),
            ],
            'paymentGateway' => [
                'provider' => 'sumopod',
                'env' => $sumopod->env(),
                'configured' => $sumopod->isConfigured(),
            ],
        ]);
    }

    public function robloxLookup(Request $request, RobloxService $robloxService): JsonResponse
    {
        $username = (string) $request->query('username', '');
        $result = $robloxService->lookupUsername($username);

        return response()->json($result['payload'], $result['status']);
    }

    /**
     * Allow buyers with a real Order ID to submit a review.
     * Every new review starts hidden (is_visible = false) until approved (Acc) by Admin.
     */
    public function submitReview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'orderCode' => ['required', 'string', 'min:6', 'max:32'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['required', 'string', 'min:5', 'max:400'],
        ], [
            'comment.min' => 'Komentar ulasan minimal 5 karakter ya.',
        ]);

        $orderCode = strtoupper(trim($validated['orderCode']));
        $order = Order::query()->where('order_code', $orderCode)->first();

        if (! $order) {
            return response()->json([
                'message' => 'Order ID tidak ditemukan. Hanya pembeli asli yang dapat mengirim ulasan.',
            ], 404);
        }

        if (Review::query()->where('order_code', $orderCode)->exists()) {
            return response()->json([
                'message' => 'Order ID ini sudah pernah mengirimkan ulasan.',
            ], 422);
        }

        $cleanComment = InputSanitizer::cleanText($validated['comment'], 400);
        if ($cleanComment === null || mb_strlen($cleanComment) < 5) {
            return response()->json([
                'message' => 'Komentar ulasan minimal 5 karakter teks yang valid.',
            ], 422);
        }

        $name = $order->roblox_username;
        $initials = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $name) ?: 'RB', 0, 2));
        $palette = ['#D97706', '#059669', '#B45309', '#7C3AED', '#0284C7', '#EA580C'];

        $review = Review::query()->create([
            'order_code' => $orderCode,
            'customer_name' => '@'.$name,
            'initials' => $initials,
            'avatar_bg' => $palette[crc32($orderCode) % count($palette)],
            'avatar_url' => InputSanitizer::sanitizeRobloxAvatarUrl($order->roblox_avatar_url),
            'display_date' => now()->format('d M Y, H:i'),
            'rating' => (int) $validated['rating'],
            'comment' => $cleanComment,
            'is_visible' => false,
        ]);

        return response()->json([
            'review' => $review->toApiArray(),
            'pendingApproval' => true,
            'message' => 'Terima kasih! Ulasan kamu sudah diterima dan akan tampil di website setelah disetujui admin.',
        ], 201);
    }

    /**
     * Record a unique storefront visit (deduplicated against page refreshes, Incognito spam, bots, and /admin).
     */
    public function recordVisit(Request $request, VisitorAnalyticsService $visitorAnalytics): JsonResponse
    {
        $validated = $request->validate([
            'visitorId' => ['nullable', 'string', 'max:80'],
            'path' => ['nullable', 'string', 'max:200'],
            'referrer' => ['nullable', 'string', 'max:300'],
        ]);

        $result = $visitorAnalytics->recordVisit(
            $request,
            $validated['visitorId'] ?? null,
            $validated['path'] ?? '/',
            $validated['referrer'] ?? null
        );

        return response()->json([
            'ok' => true,
            'counted' => (bool) ($result['counted'] ?? false),
            'isNewToday' => (bool) ($result['isNewToday'] ?? false),
        ]);
    }

    /**
     * Serve admin-uploaded community popup banner images safely from storage (survives frontend dist deploys).
     */
    public function communityBanner(string $filename)
    {
        if (! preg_match('/^[A-Za-z0-9_-]{8,80}\.(jpg|jpeg|png|webp)$/i', $filename)) {
            abort(404);
        }

        $path = storage_path('app/public/community/'.$filename);
        if (! is_file($path)) {
            abort(404);
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->file($path, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
