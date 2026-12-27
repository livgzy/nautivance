<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\ArticleOrder;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PremiumFileController extends Controller
{
    /**
     * Pratinjau gratis (halaman PDF yang dipilih admin). Dilayani lewat controller karena disimpan di disk privat.
     * Route: GET /pratinjau/{article:slug}/{key}
     */
    public function preview(Article $article, string $key): Response
    {
        // Artikel draft/arsip hanya bisa dilihat admin; orang lain mendapat 404.
        abort_unless($article->status === 'published' || auth()->user()?->is_admin, 404);

        $path = PremiumFiles::previewFor($article->id, $key);

        abort_if($path === null, 404);

        return Storage::disk('local')->response($path, 'pratinjau.pdf', [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="pratinjau.pdf"',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ]);
    }

    /**
     * Unduh file penuh. Hanya untuk pesanan yang berstatus lunas.
     * Route: GET /pesanan/{order:access_token}/unduh/{key} (nama parameter harus {order}, sama dengan $order di bawah)
     */
    public function download(ArticleOrder $order, string $key): Response
    {
        // Model kosong terjadi kalau nama parameter di route tidak sama dengan $order.
        abort_unless($order->exists, 404);

        abort_unless($order->isPaid() && $order->article_id, 403, 'Pesanan ini belum lunas.');

        $path = PremiumFiles::pathFor($order->article_id, $key);

        abort_if($path === null, 404, 'File tidak tersedia.');

        $order->increment('download_count');

        Log::info('premium.download', ['order' => $order->code, 'key' => $key, 'ip' => request()->ip()]);

        $name = Str::slug($order->article_title) ?: 'dokumen';

        return Storage::disk('local')->download($path, $name . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION)), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}