<?php

namespace App\Services;

use App\Http\Controllers\Api\OrderController;
use App\Models\Order;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class RobuxAutoFulfillmentService
{
    public static function isEnabled(): bool
    {
        return (bool) (StoreSetting::current()->robux_auto_fulfill ?? true);
    }

    public static function setEnabled(bool $enabled): void
    {
        $setting = StoreSetting::current();
        $setting->robux_auto_fulfill = $enabled;
        $setting->save();
    }

    public static function callbackUrl(): string
    {
        $explicit = trim((string) config('services.robux_worker.callback_url', ''));
        if ($explicit !== '') {
            return $explicit;
        }

        $appUrl = rtrim((string) config('app.url', 'https://remiblox.store'), '/');

        return $appUrl.'/api/webhooks/robux-worker';
    }

    public static function isValidUsername(string $username): bool
    {
        return (bool) preg_match('/^(?:[A-Za-z0-9_]{3,20}|roblox_user_\d{1,25})$/i', $username);
    }

    /**
     * Dispatch a paid REMIBLOX Via Username order to remiblox-robux-worker asynchronously.
     * Strictly idempotent via atomic conditional SQL claim (never double-sends).
     */
    public static function dispatch(Order $order, bool $force = false): array
    {
        $order->refresh();

        if ($order->mode !== 'username') {
            return [
                'ok' => false,
                'skipped' => true,
                'reason' => 'not_username_mode',
                'error' => 'Hanya pesanan Robux Via Username yang dapat dikirim lewat Robux Worker.',
            ];
        }

        if ($order->status !== 'processing') {
            return [
                'ok' => false,
                'skipped' => true,
                'reason' => 'status_not_processing',
                'error' => 'Pesanan harus berstatus Diproses (sudah lunas) untuk dikirim via Robux Worker.',
            ];
        }

        if ($order->paid_at === null) {
            return [
                'ok' => false,
                'skipped' => true,
                'reason' => 'not_paid',
                'error' => 'Pesanan belum tercatat lunas.',
            ];
        }

        if (! $force) {
            if (! self::isEnabled()) {
                if ($order->robux_status === null) {
                    Order::query()
                        ->where('id', $order->id)
                        ->whereNull('robux_status')
                        ->update([
                            'robux_status' => 'paused',
                            'robux_error' => 'Pengiriman otomatis sedang dijeda oleh admin.',
                        ]);
                }

                return ['ok' => false, 'skipped' => true, 'reason' => 'auto_fulfill_paused'];
            }

            if ($order->age_category === 'under18') {
                if ($order->robux_status === null) {
                    Order::query()
                        ->where('id', $order->id)
                        ->whereNull('robux_status')
                        ->update([
                            'robux_status' => 'manual_under18',
                            'robux_error' => 'Akun <18 Tahun: pastikan email orang tua sudah siap, lalu klik Kirim Worker di dashboard admin.',
                        ]);
                }

                return ['ok' => false, 'skipped' => true, 'reason' => 'manual_under18'];
            }
        } else {
            if (in_array((string) $order->robux_status, ['sent', 'partial_sent', 'dispatching', 'queued', 'processing'], true)) {
                return [
                    'ok' => false,
                    'skipped' => true,
                    'reason' => 'protected_status_'.$order->robux_status,
                    'error' => $order->robux_status === 'partial_sent'
                        ? 'Order ini sudah terkirim sebagian (partial). Kirim sisa Robux secara manual dari tab Robux Worker agar tidak dobel.'
                        : 'Order ini sedang diproses worker atau sudah terkirim.',
                ];
            }
        }

        $username = ltrim(trim((string) $order->roblox_username), '@');
        if (! self::isValidUsername($username)) {
            $msg = "Format username Roblox tidak valid: {$username}";
            $order->update(['robux_status' => 'failed', 'robux_error' => $msg]);

            return ['ok' => false, 'error' => $msg];
        }

        $amount = (int) $order->robux;
        if ($amount < 10 || $amount > 100000) {
            $msg = "Nominal Robux tidak valid untuk Robux Worker: {$amount} R$";
            $order->update(['robux_status' => 'failed', 'robux_error' => $msg]);

            return ['ok' => false, 'error' => $msg];
        }

        // Atomic conditional claim — guarantees at most ONE process dispatches to worker
        $claimQuery = Order::query()
            ->where('id', $order->id)
            ->where('status', 'processing');

        if ($force) {
            $claimQuery->where(function ($q) {
                $q->whereNull('robux_status')
                    ->orWhereIn('robux_status', ['failed', 'manual_under18', 'paused', 'error', 'interrupted']);
            });
        } else {
            $claimQuery->whereNull('robux_job_id')
                ->where(function ($q) {
                    $q->whereNull('robux_status')->orWhere('robux_status', 'paused');
                });
        }

        $claimed = $claimQuery->update([
            'robux_status' => 'dispatching',
            'robux_error' => null,
        ]);

        if ($claimed === 0) {
            return ['ok' => false, 'skipped' => true, 'reason' => 'already_claimed'];
        }

        Log::info("RobuxAutoFulfillmentService: dispatching {$order->order_code} -> @{$username} ({$amount} R$)");

        try {
            $res = RobuxWorkerService::sendRobuxAsync($username, $amount, $order->order_code, self::callbackUrl(), false);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => 'Gagal menghubungi Robux Worker: '.$e->getMessage()];
        }

        if (($res['ok'] ?? false) && ! empty($res['id'])) {
            Order::query()
                ->where('id', $order->id)
                ->where('robux_status', 'dispatching')
                ->update([
                    'robux_job_id' => (string) $res['id'],
                    'robux_status' => 'queued',
                    'robux_error' => null,
                ]);
            $order->refresh();

            return [
                'ok' => true,
                'job_id' => (string) $res['id'],
                'status' => $order->robux_status ?: 'queued',
                'split' => (bool) ($res['split'] ?? false),
                'strategy' => $res['strategy'] ?? null,
            ];
        }

        $errMsg = (string) ($res['error'] ?? $res['message'] ?? 'Gagal mengirim job ke Robux Worker.');
        Order::query()
            ->where('id', $order->id)
            ->where('robux_status', 'dispatching')
            ->update([
                'robux_status' => 'failed',
                'robux_error' => $errMsg,
            ]);
        $order->refresh();
        Log::warning("RobuxAutoFulfillmentService: dispatch failed for {$order->order_code}: {$errMsg}");
        WaBotService::notifyOrder($order, 'worker_failed', $errMsg);

        return ['ok' => false, 'error' => $errMsg];
    }

    /**
     * Process a completed job payload from HMAC-signed webhook or polling sync.
     */
    public static function handleJobResult(Order $order, array $job): bool
    {
        $order->refresh();

        if ($order->status === 'delivered' && $order->robux_status === 'sent') {
            return true;
        }

        if (! empty($job['dry_run'])) {
            Log::info("RobuxAutoFulfillmentService: ignoring dry_run callback for {$order->order_code}");

            return true;
        }

        $jobId = (string) ($job['id'] ?? '');
        if ($order->robux_job_id && $jobId !== '' && $order->robux_job_id !== $jobId) {
            Log::warning("RobuxAutoFulfillmentService: ignoring mismatched job_id {$jobId} for {$order->order_code}");

            return false;
        }

        $jobStatus = (string) ($job['status'] ?? '');
        if (in_array($jobStatus, ['queued', 'processing', ''], true)) {
            if ($jobStatus === 'processing' && $order->robux_status === 'queued') {
                $order->update(['robux_status' => 'processing']);
            }

            return false;
        }

        $savedProofs = self::downloadAndSaveProofs($order, $job);
        $firstProofUrl = $savedProofs[0]['url'] ?? $order->proof_image;

        if ($jobStatus === 'sent') {
            $order = OrderController::transitionOrderStatus($order, 'delivered');
            $order->update([
                'robux_job_id' => $jobId !== '' ? $jobId : $order->robux_job_id,
                'robux_status' => 'sent',
                'robux_error' => null,
                'proof_image' => $firstProofUrl,
                'robux_proofs' => ! empty($savedProofs) ? $savedProofs : $order->robux_proofs,
            ]);

            Log::info("RobuxAutoFulfillmentService: {$order->order_code} marked delivered (".count($savedProofs).' proof(s))');
            WaBotService::notifyOrder($order->fresh(), 'delivered');

            return true;
        }

        if ($jobStatus === 'partial_sent') {
            $msg = (string) ($job['message'] ?? 'Pengiriman Robux berhasil sebagian. Cek manual di tab Robux Worker.');
            $order->update([
                'robux_job_id' => $jobId !== '' ? $jobId : $order->robux_job_id,
                'robux_status' => 'partial_sent',
                'robux_error' => $msg,
                'proof_image' => $firstProofUrl,
                'robux_proofs' => ! empty($savedProofs) ? $savedProofs : $order->robux_proofs,
            ]);

            Log::error("RobuxAutoFulfillmentService: PARTIAL SEND for {$order->order_code}: {$msg}");
            WaBotService::notifyOrder($order->fresh(), 'worker_failed', 'PARTIAL SEND: '.$msg);

            return true;
        }

        $msg = trim($jobStatus.': '.($job['message'] ?? $job['error'] ?? 'Pengiriman Robux gagal.'));
        $order->update([
            'robux_job_id' => $jobId !== '' ? $jobId : $order->robux_job_id,
            'robux_status' => 'failed',
            'robux_error' => $msg,
            'robux_proofs' => ! empty($savedProofs) ? $savedProofs : $order->robux_proofs,
        ]);

        Log::warning("RobuxAutoFulfillmentService: failed for {$order->order_code}: {$msg}");
        WaBotService::notifyOrder($order->fresh(), 'worker_failed', $msg);

        return true;
    }

    /**
     * Safety net polling if worker webhook was missed.
     */
    public static function syncOrder(Order $order): bool
    {
        if ($order->status !== 'processing' || empty($order->robux_job_id)) {
            return false;
        }
        if (! in_array((string) $order->robux_status, ['queued', 'processing'], true)) {
            return false;
        }

        $res = RobuxWorkerService::jobStatus($order->robux_job_id);
        if (! ($res['ok'] ?? false) || empty($res['job']) || ! is_array($res['job'])) {
            return false;
        }

        return self::handleJobResult($order, $res['job']);
    }

    /**
     * Download transfer receipt PNG(s) from robux-worker and persist locally so they survive restarts.
     */
    private static function downloadAndSaveProofs(Order $order, array $job): array
    {
        $saved = [];
        $safeOrder = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $order->order_code) ?: 'order';

        $items = [];
        if (! empty($job['split']) && ! empty($job['chunks']) && is_array($job['chunks'])) {
            foreach ($job['chunks'] as $idx => $chunk) {
                if (! is_array($chunk)) {
                    continue;
                }
                $cid = (string) ($chunk['id'] ?? $chunk['job_id'] ?? '');
                if ($cid !== '' && ! empty($chunk['proof_file'])) {
                    $items[] = [
                        'job_id' => $cid,
                        'amount' => (int) ($chunk['amount'] ?? 0),
                        'status' => (string) ($chunk['status'] ?? ''),
                        'index' => $idx + 1,
                    ];
                }
            }
        }

        if (empty($items)) {
            $mainId = (string) ($job['id'] ?? $order->robux_job_id ?? '');
            if ($mainId !== '' && (! empty($job['proof_file']) || ($job['status'] ?? '') === 'sent')) {
                $items[] = [
                    'job_id' => $mainId,
                    'amount' => (int) ($job['amount'] ?? $order->robux),
                    'status' => (string) ($job['status'] ?? ''),
                    'index' => 1,
                ];
            }
        }

        foreach ($items as $item) {
            $png = RobuxWorkerService::jobProof($item['job_id']);
            if (! $png || strlen($png) < 100) {
                continue;
            }
            $safeJob = preg_replace('/[^A-Za-z0-9_-]/', '', $item['job_id']);
            $filename = "proof_{$safeOrder}_{$safeJob}.png";
            Storage::disk('local')->put("proofs/{$filename}", $png);

            $saved[] = [
                'job_id' => $item['job_id'],
                'amount' => $item['amount'],
                'status' => $item['status'],
                'filename' => $filename,
                'url' => "/api/orders/{$order->order_code}/proof/{$filename}",
            ];
        }

        return $saved;
    }
}
