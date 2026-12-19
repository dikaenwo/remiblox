<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WaBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminWaBotController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json(WaBotService::status());
    }

    public function pairingCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:9', 'max:20', 'regex:/^[0-9+\-\s]+$/'],
        ], [
            'phone.regex' => 'Nomor WhatsApp hanya boleh berisi angka.',
        ]);

        $res = WaBotService::requestPairingCode($validated['phone']);
        $code = (int) ($res['http_status'] ?? (($res['ok'] ?? false) ? 200 : 422));
        unset($res['http_status']);

        return response()->json($res, $code >= 200 && $code < 600 ? $code : 422);
    }

    public function updateAdminNumbers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'numbers' => ['required', 'array', 'min:1', 'max:5'],
            'numbers.*' => ['required', 'string', 'min:9', 'max:20', 'regex:/^[0-9+\-\s]+$/'],
        ]);

        $res = WaBotService::updateAdminNumbers($validated['numbers']);
        $code = (int) ($res['http_status'] ?? (($res['ok'] ?? false) ? 200 : 422));
        unset($res['http_status']);

        return response()->json($res, $code >= 200 && $code < 600 ? $code : 422);
    }

    public function reconnect(): JsonResponse
    {
        $res = WaBotService::reconnect();
        $code = (int) ($res['http_status'] ?? (($res['ok'] ?? false) ? 200 : 503));
        unset($res['http_status']);

        return response()->json($res, $code >= 200 && $code < 600 ? $code : 503);
    }

    public function logout(): JsonResponse
    {
        $res = WaBotService::logout();
        $code = (int) ($res['http_status'] ?? (($res['ok'] ?? false) ? 200 : 503));
        unset($res['http_status']);

        return response()->json($res, $code >= 200 && $code < 600 ? $code : 503);
    }

    public function testMessage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'min:9', 'max:20', 'regex:/^[0-9+\-\s]+$/'],
        ]);

        $res = WaBotService::sendTestMessage($validated['phone'] ?? null);
        $code = (int) ($res['http_status'] ?? (($res['ok'] ?? false) ? 200 : 503));
        unset($res['http_status']);

        return response()->json($res, $code >= 200 && $code < 600 ? $code : 503);
    }
}
