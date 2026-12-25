<?php

namespace App\Support;

use App\Models\ArticleOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Menerapkan status dari Midtrans ke pesanan. Dipakai bersama oleh webhook dan halaman pesanan,
 * jadi hasilnya sama dan aman dijalankan berulang (idempoten).
 */

class OrderSync
{
    /**
     * $remote = jawaban Get Status API (bukan isi notifikasi mentah dari luar).
     * Mengembalikan true kalau status pesanan berubah.
     */
    public static function apply(ArticleOrder $order, array $remote): bool
    {
        if ((string) ($remote['order_id'] ?? '') !== $order->code) {
            Log::warning('midtrans.order_mismatch', ['order' => $order->code]);

            return false;
        }

        // Jumlah dari Midtrans ("150000.00") harus sama dengan jumlah di pesanan.
        $gross = (int) round((float) ($remote['gross_amount'] ?? 0));

        if ($gross !== (int) $order->amount) {
            Log::warning('midtrans.amount_mismatch', ['order' => $order->code, 'expected' => $order->amount, 'got' => $gross]);

            return false;
        }

        $new = Midtrans::mapStatus($remote);
        $changed = false;
        $justPaid = false;

        DB::transaction(function () use ($order, $remote, $new, &$changed, &$justPaid) {
            $row = ArticleOrder::whereKey($order->id)->lockForUpdate()->first();

            if (! $row) {
                return;
            }

            // Notifikasi "pending" yang telat tiba tidak boleh menurunkan pesanan yang sudah lunas.
            if ($row->status === 'paid' && $new === 'pending') {
                return;
            }

            if ($row->status === $new) {
                return;
            }

            $row->status = $new;

            if (! empty($remote['payment_type']) && is_string($remote['payment_type'])) {
                $row->payment_type = substr($remote['payment_type'], 0, 50);
            }

            if ($new === 'paid' && $row->paid_at === null) {
                $row->paid_at = now();
                $justPaid = true;
            }

            $row->save();
            $changed = true;
        });

        if ($changed) {
            $order->refresh();
            Log::info('midtrans.order_status', ['order' => $order->code, 'status' => $new]);
        }

        if ($justPaid) {
            self::sendAccessEmail($order);
        }

        return $changed;
    }

    /**
     * Tanya Midtrans untuk pesanan yang masih pending (dipanggil halaman pesanan tiap beberapa detik).
     * Berguna saat webhook belum bisa menjangkau server, misalnya di Laragon.
     */
    public static function refresh(ArticleOrder $order): void
    {
        if ($order->status !== 'pending' || ! Midtrans::configured()) {
            return;
        }

        // Paling banyak satu pertanyaan ke Midtrans per 4 detik per pesanan. Kalau cache bermasalah
        // (tabel cache belum ada, folder tidak bisa ditulis), pembatasan dilewati: lebih baik sering
        // bertanya ke Midtrans daripada pesanan macet di "Menunggu pembayaran".
        try {
            if (! Cache::add('order-sync:' . $order->id, 1, 4)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('midtrans.cache_unavailable', ['error' => $e::class . ': ' . $e->getMessage()]);
        }

        try {
            $remote = Midtrans::fetchStatus($order->code);

            // Jejak di log supaya terlihat apa kata Midtrans untuk pesanan ini.
            Log::info('midtrans.refresh', [
                'order' => $order->code,
                'remote_status' => $remote['transaction_status'] ?? 'belum_ada_di_midtrans',
            ]);

            if ($remote) {
                self::apply($order, $remote);
            }
        } catch (\Throwable $e) {
            Log::warning('midtrans.refresh_failed', ['order' => $order->code, 'error' => $e::class . ': ' . $e->getMessage()]);
        }
    }

    // Link akses dikirim lewat email supaya pembeli tidak kehilangan akses saat menutup tab.
    private static function sendAccessEmail(ArticleOrder $order): void
    {
        try {
            $link = route('order.show', $order->access_token);

            Mail::raw(
                "Terima kasih sudah membeli \"{$order->article_title}\".\n\n"
                . "Unduh file lengkapnya di halaman pesanan berikut. Simpan link ini dan jangan dibagikan ke orang lain:\n{$link}\n\n"
                . "Kode pesanan: {$order->code}",
                fn ($m) => $m->to($order->buyer_email)->subject('Pesanan Anda: ' . $order->article_title)
            );
        } catch (\Throwable $e) {
            // Email gagal tidak boleh menggagalkan pencatatan pembayaran.
            report($e);
        }
    }
}
