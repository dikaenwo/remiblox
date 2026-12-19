<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\RobuxAutoFulfillmentService;
use App\Services\RobuxWorkerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdminRobuxWorkerController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $syncWeb = $request->boolean('sync_web', false);
        $data = RobuxWorkerService::status($syncWeb);
        $data['auto_fulfill'] = RobuxAutoFulfillmentService::isEnabled();
        $data['worker_port'] = (int) config('services.robux_worker.port', 3003);

        return response()->json($data);
    }

    public function toggleAuto(Request $request): JsonResponse
    {
        $enabled = $request->has('enabled')
            ? $request->boolean('enabled')
            : ! RobuxAutoFulfillmentService::isEnabled();

        RobuxAutoFulfillmentService::setEnabled($enabled);

        return response()->json([
            'ok' => true,
            'auto_fulfill' => $enabled,
            'message' => $enabled
                ? 'Pengiriman otomatis Robux Via Username AKTIF. Order lunas SumoPod akan langsung dikirim oleh Worker.'
                : 'Pengiriman otomatis Robux Via Username DIJEDA. Order baru akan menunggu proses manual admin.',
        ]);
    }

    public function proof(string $id): Response
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{3,40}$/', $id)) {
            abort(400);
        }

        $png = RobuxWorkerService::jobProof($id);
        if (! $png) {
            abort(404);
        }

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function refresh(string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        @set_time_limit(30);
        $res = RobuxWorkerService::refreshAccount($name);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function action(Request $request, string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        $action = (string) $request->input('action', '');
        if (! in_array($action, ['clear_limit', 'update_meta'], true)) {
            return response()->json(['ok' => false, 'error' => 'Aksi tidak diizinkan.'], 400);
        }

        $extra = [];
        if ($action === 'update_meta') {
            $extra['username'] = (string) $request->input('username', '');
            $extra['notes'] = (string) $request->input('notes', '');
        }

        return response()->json(RobuxWorkerService::accountAction($name, $action, $extra));
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'regex:/^@?(?:[A-Za-z0-9_]{3,20}|roblox_user_\d{1,25})$/i'],
            'amount' => ['required', 'integer', 'min:10', 'max:100000'],
            'container' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9_-]{2,40}$/'],
            'dry_run' => ['nullable', 'boolean'],
            'inv' => ['nullable', 'string', 'max:50'],
        ], [
            'username.regex' => 'Username Roblox tidak valid (3–20 karakter huruf/angka/underscore, atau format roblox_user_<ID>).',
            'amount.min' => 'Nominal minimal Kirim Robux adalah 10 Robux.',
        ]);

        @set_time_limit(60);
        $options = [
            'dry_run' => $request->boolean('dry_run', true),
            'auto_failover' => empty($data['container']),
            'allow_split' => empty($data['container']),
        ];
        if (! empty($data['container'])) {
            $options['container'] = $data['container'];
        }
        if (! empty($data['inv'])) {
            $options['inv'] = $data['inv'];
        }

        $res = RobuxWorkerService::sendRobux($data['username'], (int) $data['amount'], $options);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function transactions(string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        $res = RobuxWorkerService::transactions($name);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function syncTransactions(string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        @set_time_limit(30);
        $res = RobuxWorkerService::syncTransactions($name);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function saveCookie(Request $request, string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        $data = $request->validate([
            'cookie' => ['required', 'string', 'min:40', 'max:4000'],
            'force' => ['nullable', 'boolean'],
        ], [
            'cookie.required' => 'Session cookie .ROBLOSECURITY wajib diisi.',
            'cookie.min' => 'Session cookie .ROBLOSECURITY terlalu pendek / tidak lengkap.',
        ]);

        @set_time_limit(30);
        $res = RobuxWorkerService::saveWebCookie($name, $data['cookie'], $request->boolean('force', false));
        $status = ($res['ok'] ?? false)
            ? 200
            : (in_array((int) ($res['http_status'] ?? 422), [401, 409, 422, 502], true) ? (int) $res['http_status'] : 422);
        unset($res['http_status']);

        return response()->json($res, $status);
    }

    public function deleteCookie(string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        $res = RobuxWorkerService::deleteWebCookie($name);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    public function createWebAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cookie' => ['required', 'string', 'min:40', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:200'],
            'force' => ['nullable', 'boolean'],
        ], [
            'cookie.required' => 'Session cookie .ROBLOSECURITY wajib diisi.',
            'cookie.min' => 'Session cookie .ROBLOSECURITY terlalu pendek / tidak lengkap.',
        ]);

        @set_time_limit(30);
        $res = RobuxWorkerService::createWebAccount(
            $data['cookie'],
            (string) ($data['notes'] ?? ''),
            $request->boolean('force', false)
        );
        $status = ($res['ok'] ?? false)
            ? 201
            : (in_array((int) ($res['http_status'] ?? 422), [401, 409, 422, 502], true) ? (int) $res['http_status'] : 422);
        unset($res['http_status']);

        return response()->json($res, $status);
    }

    public function deleteWebAccount(string $name): JsonResponse
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{2,40}$/', $name)) {
            return response()->json(['ok' => false, 'error' => 'Nama akun tidak valid.'], 400);
        }

        $res = RobuxWorkerService::deleteWebAccount($name);

        return response()->json($res, ($res['ok'] ?? false) ? 200 : 422);
    }

    /**
     * Manual trigger / retry sending a paid Via Username order via Robux Worker from Admin Orders tab.
     */
    public function dispatchOrder(string $orderCode): JsonResponse
    {
        $order = Order::query()->where('order_code', $orderCode)->first();
        if (! $order) {
            return response()->json(['ok' => false, 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        $res = RobuxAutoFulfillmentService::dispatch($order, true);
        if (! ($res['ok'] ?? false)) {
            return response()->json([
                'ok' => false,
                'message' => $res['error'] ?? 'Gagal mengirim order ke Robux Worker.',
                'order' => $order->fresh()->toAdminApiArray(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Order berhasil dimasukkan ke antrean Robux Worker ('.($res['job_id'] ?? '-').').',
            'job_id' => $res['job_id'] ?? null,
            'order' => $order->fresh()->toAdminApiArray(),
        ]);
    }
}
