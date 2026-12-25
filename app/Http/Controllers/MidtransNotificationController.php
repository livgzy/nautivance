<?php

namespace App\Http\Controllers;

use App\Models\ArticleOrder;
use App\Support\Midtrans;
use App\Support\OrderSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->json()->all() ?: $request->all();

        if (! Midtrans::validSignature($payload)) {
            Log::warning('midtrans.invalid_signature', ['ip' => $request->ip()]);

            return response()->json(['message' => 'invalid signature'], 403);
        }

        $order = ArticleOrder::where('code', (string) $payload['order_id'])->first();

        // Notifikasi uji dari dashboard Midtrans memakai order_id acak: dijawab 200 supaya tidak diulang terus.
        if (! $order) {
            return response()->json(['message' => 'ok']);
        }

        try {
            $remote = Midtrans::fetchStatus($order->code);
        } catch (\Throwable $e) {
            report($e);

            // 503 membuat Midtrans mengirim ulang notifikasi nanti.
            return response()->json(['message' => 'try again'], 503);
        }

        if ($remote) {
            OrderSync::apply($order, $remote);
        }

        return response()->json(['message' => 'ok']);
    }
}
