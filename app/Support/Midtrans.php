<?php

namespace App\Support;

use App\Models\ArticleOrder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Klien Midtrans Snap (tanpa paket tambahan, memakai HTTP client Laravel).
 *
 * Konfigurasi di config/services.php:
 *   'midtrans' => ['server_key' => env('MIDTRANS_SERVER_KEY'), 'is_production' => env('MIDTRANS_IS_PRODUCTION', false)],
 */
class Midtrans
{
    public static function serverKey(): string
    {
        return (string) config('services.midtrans.server_key', '');
    }

    public static function configured(): bool
    {
        return self::serverKey() !== '';
    }

    private static function production(): bool
    {
        return filter_var(config('services.midtrans.is_production', false), FILTER_VALIDATE_BOOLEAN);
    }

    private static function snapUrl(): string
    {
        return self::production()
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    private static function apiBase(): string
    {
        return self::production() ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
    }

    /**
     * Buat transaksi Snap. Jumlah dan order_id diambil dari pesanan di database, bukan dari browser.
     * Mengembalikan ['token' => ..., 'redirect_url' => ...]; melempar RuntimeException kalau gagal.
     */
    public static function createSnap(ArticleOrder $order, string $itemName, string $finishUrl): array
    {
        if (! self::configured()) {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diisi.');
        }

        $name = Str::limit($itemName, 50, '');

        $response = Http::withBasicAuth(self::serverKey(), '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post(self::snapUrl(), [
                'transaction_details' => [
                    'order_id' => $order->code,
                    'gross_amount' => (int) $order->amount,
                ],
                'item_details' => [[
                    'id' => 'ARTICLE-' . (int) $order->article_id,
                    'price' => (int) $order->amount,
                    'quantity' => 1,
                    'name' => $name !== '' ? $name : 'Dokumen',
                ]],
                'customer_details' => ['email' => $order->buyer_email],
                'callbacks' => ['finish' => $finishUrl],
                'expiry' => ['unit' => 'hour', 'duration' => 24],
            ]);

        $data = $response->json();

        if (! in_array($response->status(), [200, 201], true) || empty($data['token']) || empty($data['redirect_url'])) {
            throw new \RuntimeException('Midtrans menolak transaksi (HTTP ' . $response->status() . ').');
        }

        return ['token' => (string) $data['token'], 'redirect_url' => (string) $data['redirect_url']];
    }

    /**
     * Status transaksi langsung dari Midtrans (server ke server). Null = transaksi belum ada di Midtrans.
     * Melempar RuntimeException kalau Midtrans tidak bisa dihubungi.
     */
    public static function fetchStatus(string $orderCode): ?array
    {
        if (! self::configured()) {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diisi.');
        }

        $response = Http::withBasicAuth(self::serverKey(), '')
            ->acceptJson()
            ->timeout(15)
            ->get(self::apiBase() . '/v2/' . rawurlencode($orderCode) . '/status');

        $data = $response->json();

        // Midtrans bisa menjawab HTTP 200 dengan status_code "404" di dalam isinya.
        if ($response->status() === 404 || (is_array($data) && (string) ($data['status_code'] ?? '') === '404')) {
            return null;
        }

        if (! $response->successful() || ! is_array($data) || ! isset($data['transaction_status'])) {
            throw new \RuntimeException('Midtrans status error (HTTP ' . $response->status() . ').');
        }

        return $data;
    }

    // SHA512(order_id + status_code + gross_amount + server key), tanpa pemisah.
    public static function signature(string $orderId, string $statusCode, string $grossAmount, string $serverKey): string
    {
        return hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
    }

    // Cek signature_key pada notifikasi. Nilai gross_amount dipakai persis seperti yang dikirim ("100000.00").
    public static function validSignature(array $payload): bool
    {
        $key = self::serverKey();

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field])) {
                return false;
            }
        }

        if ($key === '') {
            return false;
        }

        $expected = self::signature((string) $payload['order_id'], (string) $payload['status_code'], (string) $payload['gross_amount'], $key);

        return hash_equals($expected, strtolower((string) $payload['signature_key']));
    }

    /**
     * Terjemahkan status Midtrans ke status pesanan: pending, paid, failed, expired, refunded.
     * Kartu kredit dengan fraud_status "challenge" tetap pending sampai disetujui.
     */
    public static function mapStatus(array $data): string
    {
        $status = (string) ($data['transaction_status'] ?? '');
        $fraud = $data['fraud_status'] ?? null;

        return match (true) {
            $status === 'settlement' => 'paid',
            $status === 'capture' => ($fraud === null || $fraud === 'accept') ? 'paid' : 'pending',
            in_array($status, ['pending', 'authorize'], true) => 'pending',
            $status === 'expire' => 'expired',
            in_array($status, ['deny', 'cancel', 'failure'], true) => 'failed',
            in_array($status, ['refund', 'chargeback'], true) => 'refunded',
            in_array($status, ['partial_refund', 'partial_chargeback'], true) => 'paid',
            default => 'pending',
        };
    }
}