<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Article;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class ArticleFileController extends Controller
{
    public function show(Article $article, string $key): Response
    {
        // Dicek di sini juga, jangan hanya mengandalkan middleware grup route.
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);

        $file = PremiumFiles::locate($article->id, $key);

        abort_if($file === null, 404, 'File tidak ditemukan.');
        abort_unless(strtolower(pathinfo($file['path'], PATHINFO_EXTENSION)) === 'pdf', 404, 'Hanya file PDF yang bisa dilihat.');

        return Storage::disk($file['disk'])->response($file['path'], 'dokumen.pdf', [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="dokumen.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            // Boleh dimuat di iframe halaman admin sendiri (halaman Edit Artikel), tidak di situs lain.
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ]);
    }

}
