<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\RobuxPackage;
use App\Models\RobuxPurchaseBatch;
use App\Models\StoreSetting;
use App\Services\ProfitAccountingService;
use App\Services\SecurityAuditService;
use App\Services\SumoPodService;
use App\Services\VisitorAnalyticsService;
use App\Services\WaBotService;
use App\Support\DefaultStoreData;
use App\Support\InputSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class AdminDashboardController extends Controller
{
    public function dashboard(SumoPodService $sumopod, VisitorAnalyticsService $visitorAnalytics): JsonResponse
    {
        $orders = Order::query()
            ->orderByDesc('created_at')
            ->get();

        $delivered = $orders->where('status', 'delivered');
        $pending = $orders->where('status', '!=', 'delivered');

        $totalOrders = $orders->count();
        $deliveredRevenue = (int) $delivered->sum('total');
        $pendingRevenue = (int) $pending->sum('total');
        $totalRobuxSent = (int) $delivered->sum('robux');
        $avgOrder = $totalOrders > 0 ? (int) round($orders->sum('total') / $totalOrders) : 0;

        // Build 7-day revenue chart ending today ("Hari Ini")
        $dayNames = [
            0 => 'Min',
            1 => 'Sen',
            2 => 'Sel',
            3 => 'Rab',
            4 => 'Kam',
            5 => 'Jum',
            6 => 'Sab',
        ];

        $weeklyChart = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = now()->subDays($i);
            $dateKey = $date->toDateString();

            $dayOrders = $orders->filter(
                fn (Order $o) => $o->created_at && $o->created_at->toDateString() === $dateKey
            );

            $weeklyChart[] = [
                'day' => $i === 0 ? 'Hari Ini' : ($dayNames[(int) $date->dayOfWeek] ?? $date->format('D')),
                'revenue' => (int) $dayOrders->where('status', 'delivered')->sum('total'),
                'orders' => $dayOrders->count(),
            ];
        }

        $orderStatusByCode = $orders->pluck('status', 'order_code');
        $orderAvatarByCode = $orders->pluck('roblox_avatar_url', 'order_code');
        $reviews = Review::query()
            ->orderBy('is_visible')
            ->orderByDesc('id')
            ->get();
        $pendingReviewsCount = $reviews->where('is_visible', false)->count();

        $setting = StoreSetting::current();
        $profitSummary = $this->buildProfitSummary($delivered, $setting);

        return response()->json([
            'metrics' => [
                'totalOrders' => $totalOrders,
                'deliveredCount' => $delivered->count(),
                'pendingCount' => $pending->count(),
                'deliveredRevenue' => $deliveredRevenue,
                'pendingRevenue' => $pendingRevenue,
                'totalRobuxSent' => $totalRobuxSent,
                'avgOrder' => $avgOrder,
                'pendingReviewsCount' => $pendingReviewsCount,
            ],
            'profit' => $profitSummary,
            'weeklyChart' => $weeklyChart,
            'visitors' => $visitorAnalytics->getAdminSummary($totalOrders),
            'security' => SecurityAuditService::getAdminSummary(),
            'orders' => $orders->map(fn (Order $o) => $o->toAdminApiArray())->values()->all(),
            'reviews' => $reviews
                ->map(fn (Review $r) => $r->toAdminArray(
                    $orderStatusByCode->get($r->order_code),
                    $orderAvatarByCode->get($r->order_code)
                ))
                ->values()
                ->all(),
            'storeConfig' => StoreSetting::buildStoreConfig(),
            'sumopodConfig' => $sumopod->webhookConfigStatus(),
        ]);
    }

    public function updateSumopodWebhook(Request $request, SumoPodService $sumopod): JsonResponse
    {
        $validated = $request->validate([
            'webhookToken' => ['nullable', 'string', 'max:255'],
            'webhookSecret' => ['nullable', 'string', 'max:255'],
        ]);

        $setting = StoreSetting::current();
        if (array_key_exists('webhookToken', $validated)) {
            $token = trim((string) ($validated['webhookToken'] ?? ''));
            $setting->encrypted_sumopod_webhook_token = $token !== '' ? Crypt::encryptString($token) : null;
        }
        if (array_key_exists('webhookSecret', $validated)) {
            $secret = trim((string) ($validated['webhookSecret'] ?? ''));
            $setting->encrypted_sumopod_webhook_secret = $secret !== '' ? Crypt::encryptString($secret) : null;
        }
        $setting->save();

        return response()->json([
            'ok' => true,
            'message' => 'Pengaturan Webhook SumoPod berhasil disimpan terenkripsi.',
            'sumopodConfig' => $sumopod->webhookConfigStatus(),
        ]);
    }

    public function updateOrderStatus(Request $request, string $orderCode): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending_payment', 'verifying', 'processing', 'delivered'])],
        ]);

        $order = Order::query()->where('order_code', $orderCode)->first();
        if (! $order) {
            return response()->json(['message' => 'Pesanan tidak ditemukan.'], 404);
        }

        $prevStatus = $order->status;
        $updated = OrderController::transitionOrderStatus($order, $validated['status']);

        if ($prevStatus !== 'delivered' && $updated->status === 'delivered') {
            WaBotService::notifyOrder($updated, 'delivered');
        }

        return response()->json([
            'order' => $updated->toAdminApiArray(),
        ]);
    }

    public function deleteOrder(string $orderCode): JsonResponse
    {
        $order = Order::query()->where('order_code', $orderCode)->first();
        if (! $order) {
            return response()->json(['message' => 'Pesanan tidak ditemukan.'], 404);
        }

        $order->delete();

        return response()->json([
            'ok' => true,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'storeOpen' => ['required', 'boolean'],
            'robuxStock' => ['required', 'integer', 'min:0', 'max:999999999'],
            'usernameRatePer100' => ['required', 'integer', 'min:1000', 'max:500000'],
            'usernameMidRatePer100' => ['nullable', 'integer', 'min:1000', 'max:500000'],
            'usernameBulkRatePer100' => ['nullable', 'integer', 'min:1000', 'max:500000'],
        ]);

        $setting = StoreSetting::current();
        $updateData = [
            'store_open' => (bool) $validated['storeOpen'],
            'robux_stock' => (int) $validated['robuxStock'],
            'username_rate_per_100' => (int) $validated['usernameRatePer100'],
        ];
        if (array_key_exists('usernameMidRatePer100', $validated) && $validated['usernameMidRatePer100'] !== null) {
            $updateData['username_mid_rate_per_100'] = (int) $validated['usernameMidRatePer100'];
        }
        if (array_key_exists('usernameBulkRatePer100', $validated) && $validated['usernameBulkRatePer100'] !== null) {
            $updateData['username_bulk_rate_per_100'] = (int) $validated['usernameBulkRatePer100'];
        }
        $setting->update($updateData);

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function updateCommunityPopup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'badge' => ['nullable', 'string', 'max:60'],
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['required', 'string', 'min:5', 'max:400'],
            'waLabel' => ['nullable', 'string', 'max:40'],
            'waUrl' => ['nullable', 'string', 'max:500', 'regex:/^(https:\/\/.+)?$/i'],
            'igLabel' => ['nullable', 'string', 'max:40'],
            'igUrl' => ['nullable', 'string', 'max:500', 'regex:/^(https:\/\/.+)?$/i'],
            'bannerUrl' => ['nullable', 'string', 'max:255', 'regex:/^\/(images|api\/store\/banner)\/[A-Za-z0-9._-]+$/'],
            'bumpVersion' => ['nullable', 'boolean'],
        ], [
            'waUrl.regex' => 'Link Grup WhatsApp harus diawali https:// (contoh: https://chat.whatsapp.com/...).',
            'igUrl.regex' => 'Link Instagram harus diawali https:// (contoh: https://instagram.com/remiblox.store).',
            'bannerUrl.regex' => 'URL banner tidak valid.',
        ]);

        $setting = StoreSetting::current();
        $nextVersion = (int) ($setting->community_popup_version ?: 1);
        if ($request->boolean('bumpVersion', false)) {
            $nextVersion++;
        }

        $setting->update([
            'community_popup_enabled' => (bool) $validated['enabled'],
            'community_popup_version' => $nextVersion,
            'community_popup_badge' => InputSanitizer::cleanText($validated['badge'] ?? null, 60) ?: 'KOMUNITAS RESMI',
            'community_popup_title' => InputSanitizer::cleanText($validated['title'], 120) ?: 'Gabung Komunitas REMIBLOX',
            'community_popup_description' => InputSanitizer::cleanText($validated['description'], 400) ?: '',
            'community_popup_wa_label' => InputSanitizer::cleanText($validated['waLabel'] ?? null, 40) ?: 'Grup WhatsApp',
            'community_popup_wa_url' => trim((string) ($validated['waUrl'] ?? '')),
            'community_popup_ig_label' => InputSanitizer::cleanText($validated['igLabel'] ?? null, 40) ?: 'Follow Instagram',
            'community_popup_ig_url' => trim((string) ($validated['igUrl'] ?? '')),
            'community_popup_banner_url' => ! empty($validated['bannerUrl'])
                ? (string) $validated['bannerUrl']
                : ($setting->community_popup_banner_url ?: '/images/remiblox-community-banner.jpg'),
        ]);

        return response()->json([
            'ok' => true,
            'message' => $request->boolean('bumpVersion', false)
                ? 'Popup komunitas disimpan & akan tampil ulang ke semua pengunjung!'
                : 'Pengaturan Popup Komunitas berhasil disimpan!',
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function uploadCommunityBanner(Request $request): JsonResponse
    {
        $request->validate([
            'banner' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'banner.required' => 'Pilih file gambar banner terlebih dahulu.',
            'banner.image' => 'File harus berupa gambar (JPG, PNG, atau WEBP).',
            'banner.mimes' => 'Format banner hanya mendukung JPG, PNG, atau WEBP.',
            'banner.max' => 'Ukuran gambar banner maksimal 2 MB.',
        ]);

        $file = $request->file('banner');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $ext = 'jpg';
        }

        $dir = storage_path('app/public/community');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $filename = 'community_'.bin2hex(random_bytes(8)).'.'.$ext;
        $file->move($dir, $filename);

        $setting = StoreSetting::current();
        $oldUrl = (string) ($setting->community_popup_banner_url ?? '');
        if (str_starts_with($oldUrl, '/api/store/banner/')) {
            $oldName = basename($oldUrl);
            $oldPath = $dir.'/'.$oldName;
            if ($oldName !== $filename && is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $setting->update([
            'community_popup_banner_url' => '/api/store/banner/'.$filename,
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Banner baru berhasil diupload & langsung aktif di popup komunitas!',
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function updateProfitConfig(Request $request, ProfitAccountingService $profitService): JsonResponse
    {
        $validated = $request->validate([
            'robuxCostPer1000' => ['required', 'integer', 'min:1000', 'max:1000000'],
            'monthlyFixedCost' => ['required', 'integer', 'min:0', 'max:50000000'],
        ]);

        $setting = StoreSetting::current();
        $setting->update([
            'robux_cost_per_1000' => (int) $validated['robuxCostPer1000'],
            'monthly_fixed_cost' => (int) $validated['monthlyFixedCost'],
        ]);

        $delivered = Order::query()->where('status', 'delivered')->get();

        return response()->json([
            'ok' => true,
            'message' => 'Pengaturan modal default & biaya tetap bulanan berhasil disimpan!',
            'profit' => $profitService->buildProfitSummary($delivered, $setting->fresh()),
        ]);
    }

    public function createStockBatch(Request $request, ProfitAccountingService $profitService): JsonResponse
    {
        $category = (string) $request->input('category', RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK);
        if ($category === '') {
            $category = RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK;
        }

        $isRobuxStock = $category === RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK;

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(RobuxPurchaseBatch::ALLOWED_CATEGORIES)],
            'robuxAmount' => $isRobuxStock
                ? ['required', 'integer', 'min:10', 'max:10000000']
                : ['nullable', 'integer', 'min:0', 'max:10000000'],
            'totalCost' => ['required', 'integer', 'min:100', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:180'],
            'purchasedAt' => ['nullable', 'date'],
        ], [
            'robuxAmount.required' => 'Jumlah Robux wajib diisi untuk kategori Stok Robux.',
            'robuxAmount.min' => 'Jumlah Robux minimal 10 R$.',
            'totalCost.min' => 'Nominal modal minimal Rp 100.',
        ]);

        $totalCost = (int) $validated['totalCost'];
        $robuxAmount = $isRobuxStock ? (int) $validated['robuxAmount'] : 0;
        $costPer1000 = $isRobuxStock ? (int) round(($totalCost / $robuxAmount) * 1000) : 0;
        $cleanNote = InputSanitizer::cleanText($validated['note'] ?? null, 180);
        $purchasedAt = ! empty($validated['purchasedAt'])
            ? Carbon::parse((string) $validated['purchasedAt'])
            : now();

        RobuxPurchaseBatch::query()->create([
            'category' => $category,
            'purchased_at' => $purchasedAt,
            'robux_amount' => $robuxAmount,
            'total_cost' => $totalCost,
            'cost_per_1000' => $costPer1000,
            'note' => $cleanNote,
        ]);

        $setting = StoreSetting::current();
        if ($isRobuxStock && $costPer1000 > 0) {
            // Also keep fallback default synced to the latest stock purchase rate
            $setting->update([
                'robux_cost_per_1000' => $costPer1000,
            ]);
        }

        $delivered = Order::query()->where('status', 'delivered')->get();
        $formattedCost = 'Rp '.number_format($totalCost, 0, ',', '.');
        $message = $isRobuxStock
            ? "Stok Robux +{$robuxAmount} R$ ({$formattedCost}) dicatat ke HPP FIFO & BEP!"
            : 'Modal '.RobuxPurchaseBatch::categoryLabel($category)." ({$formattedCost}) dicatat ke Buku Modal & BEP!";

        return response()->json([
            'ok' => true,
            'message' => $message,
            'profit' => $profitService->buildProfitSummary($delivered, $setting->fresh()),
        ], 201);
    }

    public function deleteStockBatch(int $batchId, ProfitAccountingService $profitService): JsonResponse
    {
        $batch = RobuxPurchaseBatch::query()->find($batchId);
        if (! $batch) {
            return response()->json(['message' => 'Catatan modal tidak ditemukan.'], 404);
        }

        $wasStock = ($batch->category ?: RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK) === RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK;
        $batch->delete();

        $setting = StoreSetting::current();
        $delivered = Order::query()->where('status', 'delivered')->get();

        return response()->json([
            'ok' => true,
            'message' => $wasStock
                ? 'Batch stok dihapus & HPP FIFO otomatis dihitung ulang.'
                : 'Catatan pengeluaran modal dihapus & BEP otomatis dihitung ulang.',
            'profit' => $profitService->buildProfitSummary($delivered, $setting),
        ]);
    }

    /**
     * @param  Collection<int, Order>  $delivered
     */
    private function buildProfitSummary(Collection $delivered, StoreSetting $setting): array
    {
        return app(ProfitAccountingService::class)->buildProfitSummary($delivered, $setting);
    }

    public function updatePackage(Request $request, string $pkgCode): JsonResponse
    {
        $validated = $request->validate([
            'price' => ['required', 'integer', 'min:1000', 'max:100000000'],
        ]);

        $pkg = RobuxPackage::query()->where('code', $pkgCode)->first();
        if (! $pkg) {
            return response()->json(['message' => 'Paket tidak ditemukan.'], 404);
        }

        $pkg->update([
            'price' => (int) $validated['price'],
        ]);

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function resetConfig(): JsonResponse
    {
        DefaultStoreData::resetStoreDefaults();

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function createPromo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'type' => ['required', Rule::in(['flat', 'percent'])],
            'value' => ['required', 'integer', 'min:1'],
            'minSpend' => ['required', 'integer', 'min:0'],
            'label' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $cleanCode = strtoupper(trim($validated['code']));
        $val = (int) $validated['value'];
        if ($validated['type'] === 'percent') {
            $val = min(80, $val);
        }

        PromoCode::query()->updateOrCreate(
            ['code' => $cleanCode],
            [
                'type' => $validated['type'],
                'value' => $val,
                'min_spend' => (int) $validated['minSpend'],
                'label' => InputSanitizer::cleanText($validated['label'], 255) ?? $cleanCode,
                'is_active' => true,
            ]
        );

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ], 201);
    }

    public function deletePromo(string $code): JsonResponse
    {
        $cleanCode = strtoupper(trim($code));
        $promo = PromoCode::query()->where('code', $cleanCode)->first();
        if (! $promo) {
            return response()->json(['message' => 'Kode promo tidak ditemukan.'], 404);
        }

        $promo->delete();

        return response()->json([
            'storeConfig' => StoreSetting::buildStoreConfig(),
        ]);
    }

    public function updateReviewVisibility(Request $request, int $reviewId): JsonResponse
    {
        $validated = $request->validate([
            'isVisible' => ['required', 'boolean'],
        ]);

        $review = Review::query()->find($reviewId);
        if (! $review) {
            return response()->json(['message' => 'Ulasan tidak ditemukan.'], 404);
        }

        $review->update([
            'is_visible' => (bool) $validated['isVisible'],
        ]);

        $orderRow = $review->order_code
            ? Order::query()->where('order_code', $review->order_code)->first(['status', 'roblox_avatar_url'])
            : null;

        return response()->json([
            'review' => $review->toAdminArray($orderRow?->status, $orderRow?->roblox_avatar_url),
            'message' => $review->is_visible
                ? 'Ulasan disetujui (Acc) & sekarang tampil di halaman utama!'
                : 'Ulasan disembunyikan dari halaman utama.',
        ]);
    }

    public function deleteReview(int $reviewId): JsonResponse
    {
        $review = Review::query()->find($reviewId);
        if (! $review) {
            return response()->json(['message' => 'Ulasan tidak ditemukan.'], 404);
        }

        $review->delete();

        return response()->json([
            'ok' => true,
            'message' => 'Ulasan berhasil dihapus.',
        ]);
    }
}
