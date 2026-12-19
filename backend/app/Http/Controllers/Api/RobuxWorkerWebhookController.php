<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\RobuxAutoFulfillmentService;
use App\Services\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RobuxWorkerWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $secret = trim((string) config('services.robux_worker.secret', ''));
        if ($secret === '') {
            Log::error('RobuxWorkerWebhook: ROBUX_WORKER_SECRET belum dikonfigurasi.');

            return response()->json(['ok' => false, 'message' => 'Webhook worker belum dikonfigurasi.'], 503);
        }

        $rawBody = (string) $request->getContent();
        $signature = trim((string) $request->header('X-Worker-Signature', ''));
        $expected = hash_hmac('sha256', $rawBody, $secret);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('RobuxWorkerWebhook: signature HMAC tidak valid.');
            SecurityAuditService::record(
                $request,
                'worker_webhook_spoof',
                'critical',
                'Percobaan spoofing webhook Robux Worker (signature HMAC-SHA256 tidak valid)'
            );

            return response()->json(['ok' => false, 'message' => 'Signature tidak valid.'], 403);
        }

        $payload = $request->json()->all();
        if (! is_array($payload) || empty($payload)) {
            return response()->json(['ok' => false, 'message' => 'Payload kosong.'], 400);
        }

        $jobId = trim((string) ($payload['id'] ?? ''));
        $inv = trim((string) ($payload['inv'] ?? ''));

        $order = null;
        if ($jobId !== '') {
            $order = Order::query()->where('robux_job_id', $jobId)->first();
        }
        if (! $order && $inv !== '') {
            $order = Order::query()->where('order_code', $inv)->first();
        }

        if (! $order) {
            Log::info("RobuxWorkerWebhook: order tidak ditemukan untuk job={$jobId} inv={$inv}");

            return response()->json(['ok' => true, 'ignored' => true]);
        }

        RobuxAutoFulfillmentService::handleJobResult($order, $payload);

        return response()->json([
            'ok' => true,
            'order' => $order->order_code,
            'status' => $order->fresh()->status,
        ]);
    }
}
