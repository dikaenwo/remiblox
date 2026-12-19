<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\RobuxAutoFulfillmentService;
use App\Services\SecurityAuditService;
use App\Services\SumoPodService;
use App\Services\WaBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SumoPodPaymentController extends Controller
{
    /**
     * Official SumoPod Managed Payment Webhook (POST /api/payments/sumopod/webhook).
     * Verifies X-Webhook-Token or Svix HMAC + replay window/ID, enforces payment_id binding,
     * mandatory exact-amount verification, atomic DB lock, and immutable state machine.
     */
    public function webhook(Request $request, SumoPodService $sumopod): JsonResponse
    {
        $verify = $sumopod->verifyWebhook($request);
        if (! $verify['ok']) {
            $isReplay = ! empty($verify['replayed']);
            Log::warning('SumoPod webhook rejected', [
                'status' => $verify['status'],
                'replayed' => $isReplay,
                'message' => $verify['message'] ?? 'rejected',
            ]);

            SecurityAuditService::record(
                $request,
                $isReplay ? 'webhook_replay' : 'webhook_spoof',
                $isReplay ? 'high' : 'critical',
                $isReplay
                    ? 'Webhook replay SumoPod (Svix ID duplikat) diblokir'
                    : 'Percobaan spoofing webhook SumoPod: '.($verify['message'] ?? 'signature tidak valid'),
                ['status' => $verify['status']]
            );

            return response()->json([
                'ok' => false,
                'message' => $verify['message'] ?? 'Webhook verification failed.',
            ], $verify['status']);
        }

        $body = $request->json()->all();
        if (! is_array($body) || empty($body)) {
            return response()->json(['ok' => true, 'message' => 'Webhook test ping diterima.']);
        }

        $event = strtolower(trim((string) ($body['event'] ?? $body['type'] ?? '')));
        $data = (isset($body['data']) && is_array($body['data'])) ? $body['data'] : $body;

        $paymentId = trim((string) ($data['payment_id'] ?? $data['id'] ?? ''));
        $orderCode = trim((string) ($data['order_id'] ?? ''));
        $status = strtolower(trim((string) ($data['status'] ?? '')));

        // Handle SumoPod "Save & Test" ping gracefully (no real order_id)
        if ($event === 'webhook.test' || $event === 'test' || ($orderCode === '' && $paymentId === '')) {
            return response()->json([
                'ok' => true,
                'message' => 'Webhook REMIBLOX aktif dan terverifikasi.',
            ]);
        }

        $isCompleted = $event === 'payment.completed'
            || in_array($status, ['completed', 'paid', 'settled', 'success'], true);

        $isFailedOrExpired = in_array($event, ['payment.failed', 'payment.expired'], true)
            || in_array($status, ['failed', 'expired', 'cancelled', 'canceled'], true);

        $outcome = DB::transaction(function () use (
            $request,
            $orderCode,
            $paymentId,
            $event,
            $status,
            $data,
            $isCompleted,
            $isFailedOrExpired
        ) {
            $order = null;
            if ($orderCode !== '') {
                $order = Order::query()->where('order_code', $orderCode)->lockForUpdate()->first();
            }
            if (! $order && $paymentId !== '') {
                $order = Order::query()->where('sumopod_payment_id', $paymentId)->lockForUpdate()->first();
            }

            if (! $order) {
                Log::info('SumoPod webhook: order not found', [
                    'event' => $event,
                    'order_id' => $orderCode,
                    'payment_id' => $paymentId,
                ]);

                return ['http' => 200, 'body' => ['ok' => true, 'ignored' => true], 'dispatchOrderId' => null];
            }

            // Strict payment_id binding: reject mismatched payment_id for an already-bound order
            if (
                $paymentId !== ''
                && ! empty($order->sumopod_payment_id)
                && ! hash_equals((string) $order->sumopod_payment_id, $paymentId)
            ) {
                SecurityAuditService::record(
                    $request,
                    'webhook_payment_id_mismatch',
                    'critical',
                    "Payment ID webhook tidak cocok untuk {$order->order_code}",
                    [
                        'order' => $order->order_code,
                        'expected_payment_id' => $order->sumopod_payment_id,
                        'received_payment_id' => $paymentId,
                    ]
                );

                return [
                    'http' => 403,
                    'body' => ['ok' => false, 'message' => 'Payment ID tidak sesuai dengan pesanan.'],
                    'dispatchOrderId' => null,
                ];
            }

            // Mandatory exact amount verification on completion events (blocks missing/0/underpaid settlement)
            if ($isCompleted) {
                $receivedRaw = $data['amount'] ?? null;
                $receivedAmount = is_numeric($receivedRaw) ? (int) round((float) $receivedRaw) : -1;
                if ($receivedAmount <= 0 || $receivedAmount !== (int) $order->total) {
                    Log::warning('SumoPod webhook amount mismatch', [
                        'order' => $order->order_code,
                        'expected' => $order->total,
                        'received' => $receivedRaw,
                    ]);
                    SecurityAuditService::record(
                        $request,
                        'webhook_amount_mismatch',
                        'critical',
                        "Nominal webhook tidak sesuai untuk {$order->order_code} (harus Rp {$order->total})",
                        [
                            'order' => $order->order_code,
                            'expected' => (int) $order->total,
                            'received' => $receivedRaw,
                        ]
                    );

                    return [
                        'http' => 422,
                        'body' => ['ok' => false, 'message' => 'Nominal pembayaran tidak sesuai.'],
                        'dispatchOrderId' => null,
                    ];
                }
            }

            // Immutable state-machine guard: never let late failed/expired webhooks downgrade a paid/delivered order
            $alreadyPaid = in_array($order->status, ['processing', 'delivered'], true);
            if ($alreadyPaid && ! $isCompleted) {
                Log::info('SumoPod webhook: ignored stale non-completed event for already-paid order', [
                    'order' => $order->order_code,
                    'current_status' => $order->status,
                    'event' => $event,
                    'status' => $status,
                ]);

                return [
                    'http' => 200,
                    'body' => ['ok' => true, 'ignored' => 'IGNORED_STALE', 'order' => $order->order_code, 'status' => $order->status],
                    'dispatchOrderId' => null,
                ];
            }

            if ($paymentId !== '' && empty($order->sumopod_payment_id)) {
                $order->sumopod_payment_id = $paymentId;
            }
            if (isset($data['fee']) && is_numeric($data['fee'])) {
                $order->sumopod_fee = (int) $data['fee'];
            }
            if (isset($data['net_amount']) && is_numeric($data['net_amount'])) {
                $order->sumopod_net_amount = (int) $data['net_amount'];
            }

            $dispatchOrderId = null;

            if ($isCompleted) {
                $order->sumopod_status = 'completed';
                $order->save();

                if ($order->status === 'pending_payment') {
                    $order = OrderController::transitionOrderStatus($order, 'processing');
                }

                if ($order->mode === 'username' && $order->status === 'processing') {
                    $dispatchOrderId = $order->id;
                }
            } elseif ($isFailedOrExpired) {
                $order->sumopod_status = $status !== '' ? $status : ($event === 'payment.expired' ? 'expired' : 'failed');
                $order->save();
            } elseif ($status !== '') {
                $order->sumopod_status = $status;
                $order->save();
            }

            return [
                'http' => 200,
                'body' => [
                    'ok' => true,
                    'order' => $order->order_code,
                    'status' => $order->fresh()->status,
                ],
                'dispatchOrderId' => $dispatchOrderId,
            ];
        });

        // Trigger WA notification & automated Robux delivery OUTSIDE DB transaction lock
        if (! empty($outcome['dispatchOrderId'])) {
            $paidOrder = Order::query()->find($outcome['dispatchOrderId']);
            if ($paidOrder) {
                WaBotService::notifyOrder($paidOrder, 'paid');
                RobuxAutoFulfillmentService::dispatch($paidOrder, false);
            }
        }

        return response()->json($outcome['body'], $outcome['http']);
    }

    /**
     * Poll order payment + Robux Worker status cleanly for frontend CheckoutModal & Order Tracker.
     */
    public function checkStatus(string $orderCode, SumoPodService $sumopod): JsonResponse
    {
        $order = Order::query()->where('order_code', $orderCode)->first();
        if (! $order) {
            return response()->json(['message' => 'Pesanan tidak ditemukan.'], 404);
        }

        // Backfill inline QRIS image for unpaid orders that only have payment_link_url
        if (
            $order->status === 'pending_payment'
            && empty($order->sumopod_payment_code)
            && ! empty($order->sumopod_payment_url)
        ) {
            $inlineQr = $sumopod->extractInlineQrSvgDataUri($order->sumopod_payment_url);
            if ($inlineQr !== null) {
                $order->sumopod_payment_code = $inlineQr;
                $order->save();
            }
        }

        // Safety net: if worker job is in-flight, poll worker status in case callback was delayed
        if ($order->status === 'processing' && $order->robux_job_id) {
            RobuxAutoFulfillmentService::syncOrder($order);
            $order->refresh();
        }

        $paid = $order->status !== 'pending_payment';
        $message = match ($order->status) {
            'delivered' => 'Pembayaran lunas & Robux berhasil dikirim ke akun Roblox kamu!',
            'processing' => match ($order->robux_status) {
                'queued', 'processing', 'dispatching' => 'Pembayaran lunas! Robux Worker sedang mengirim Robux otomatis...',
                'manual_under18' => 'Pembayaran lunas! Akun <18 Tahun sedang diverifikasi admin sebelum pengiriman.',
                'failed' => 'Pembayaran lunas! Tim admin REMIBLOX sedang memproses pengiriman Robux kamu.',
                default => 'Pembayaran terkonfirmasi LUNAS oleh SumoPod! Pesanan sedang diproses.',
            },
            'verifying' => 'Pembayaran sedang diverifikasi oleh sistem.',
            default => $order->sumopod_status === 'expired'
                ? 'Tagihan QRIS telah kedaluwarsa. Silakan buat pesanan baru.'
                : ($order->sumopod_status === 'failed'
                    ? 'Pembayaran gagal. Silakan coba lagi.'
                    : 'Menunggu pembayaran QRIS SumoPod. Status otomatis update setelah scan berhasil.'),
        };

        return response()->json([
            'order' => $order->toApiArray(),
            'gatewayConfigured' => $sumopod->isConfigured(),
            'gatewayEnv' => $sumopod->env(),
            'paid' => $paid,
            'statusCode' => $order->sumopod_status ?: 'pending',
            'message' => $message,
        ]);
    }

    /**
     * Serve saved Robux transfer receipt PNG for a specific order (safe filename allowlist).
     */
    public function orderProof(string $orderCode, string $filename): Response
    {
        if (! preg_match('/^[A-Za-z0-9._-]{5,120}\.png$/', $filename)) {
            abort(400);
        }

        $order = Order::query()->where('order_code', $orderCode)->first();
        if (! $order) {
            abort(404);
        }

        $safeOrder = preg_replace('/[^A-Za-z0-9_-]/', '', $order->order_code);
        if (! str_starts_with($filename, "proof_{$safeOrder}_")) {
            abort(403);
        }

        $path = "proofs/{$filename}";
        if (! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=600',
        ]);
    }
}
