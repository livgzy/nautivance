<?php

namespace App\Support;

use App\Models\ArticleProduct;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Memindahkan file field artikel antara penyimpanan publik dan privat sesuai status harga.
 *
 *  - Artikel gratis : file di disk 'public' ("resources/xxx.pdf"), bisa dibuka lewat /storage/...
 *  - Artikel berbayar: file di disk 'local' (privat) ("premium/xxx.pdf"), TIDAK punya URL publik.
 *                      Hanya controller unduhan (setelah pembayaran lunas) yang bisa membacanya.
 *  - Pratinjau       : "previews/xxx.pdf" di disk 'local', dilayani oleh controller pratinjau.
 *
 * sync() idempoten: aman dipanggil berkali-kali (setelah simpan artikel, atau setelah harga diubah).
 */
class PremiumFiles
{
    public const PREMIUM_PATTERN = '#^premium/[A-Za-z0-9_-]{8,80}\.[A-Za-z0-9]{1,5}$#';

    public static function isPremiumPath(string $path): bool
    {
        return (bool) preg_match(self::PREMIUM_PATTERN, $path);
    }

    public static function isPublicPath(string $path): bool
    {
        return (bool) preg_match('#^resources/[A-Za-z0-9._/ -]+$#', $path) && ! str_contains($path, '..');
    }

    // "premium/abc.pdf" -> "previews/abc.pdf"
    public static function previewPath(string $premiumPath): string
    {
        return 'previews/' . pathinfo($premiumPath, PATHINFO_FILENAME) . '.pdf';
    }

    /**
     * Rencana tindakan per field file: to_premium, to_public, atau keep. Fungsi murni (tanpa akses disk/database).
     */
    public static function plan(array $values, array $fileKeys, bool $paid): array
    {
        $out = [];

        foreach ($fileKeys as $key) {
            $v = $values[$key] ?? null;

            if (! is_string($v) || $v === '') {
                continue;
            }

            if ($paid && self::isPublicPath($v)) {
                $out[$key] = 'to_premium';
            } elseif (! $paid && self::isPremiumPath($v)) {
                $out[$key] = 'to_public';
            } else {
                $out[$key] = 'keep';
            }
        }

        return $out;
    }

    /**
     * Daftar field file milik artikel (hanya baca): key, label, premium?, ekstensi, ada pratinjau?
     */
    // True kalau file yang tercatat di database (path premium atau resources/) benar-benar ada di penyimpanannya.
    // Path dengan pola tak dikenal (mis. "../x") dianggap tidak ada.
    public static function exists(string $path): bool
    {
        if (self::isPremiumPath($path)) {
            return Storage::disk('local')->exists($path);
        }

        return self::isPublicPath($path) && Storage::disk('public')->exists($path);
    }

    public static function files(int $articleId): array
    {
        $ctx = self::load($articleId);

        if (! $ctx) {
            return [];
        }

        $local = Storage::disk('local');
        $out = [];

        foreach ($ctx['keys'] as $key) {
            $v = $ctx['values'][$key] ?? null;

            if (! is_string($v) || $v === '') {
                continue;
            }

            $premium = self::isPremiumPath($v);

            // missing = tercatat di database tetapi filenya tidak ada di penyimpanan (mis. folder storage terhapus
            // saat deploy, atau file dihapus manual). Path dengan pola tak dikenal juga dianggap tidak ditemukan.
            $exists = self::exists($v);

            $out[] = [
                'key' => $key,
                'label' => $ctx['labels'][$key] ?? $key,
                'premium' => $premium,
                'ext' => strtolower(pathinfo($v, PATHINFO_EXTENSION)),
                'has_preview' => $premium && $local->exists(self::previewPath($v)),
                'missing' => ! $exists,
                // Berubah kalau file diganti; dipakai sebagai :key komponen pratinjau supaya iframe dimuat ulang.
                'version' => substr(md5($v), 0, 12),
            ];
        }

        return $out;
    }

    // Path file premium milik field $key kalau valid dan ada di disk privat; selain itu null.
    public static function pathFor(int $articleId, string $key): ?string
    {
        $ctx = self::load($articleId);

        if (! $ctx || ! in_array($key, $ctx['keys'], true)) {
            return null;
        }

        $v = $ctx['values'][$key] ?? null;

        return is_string($v) && self::isPremiumPath($v) && Storage::disk('local')->exists($v) ? $v : null;
    }

    // Untuk admin: lokasi file field $key, baik di disk privat (berbayar) maupun publik (gratis).
    // Mengembalikan ['disk' => 'local'|'public', 'path' => ...] atau null kalau field bukan file / file tidak ada.
    public static function locate(int $articleId, string $key): ?array
    {
        $ctx = self::load($articleId);

        if (! $ctx || ! in_array($key, $ctx['keys'], true)) {
            return null;
        }

        $v = $ctx['values'][$key] ?? null;

        if (! is_string($v) || $v === '') {
            return null;
        }

        if (self::isPremiumPath($v)) {
            return Storage::disk('local')->exists($v) ? ['disk' => 'local', 'path' => $v] : null;
        }

        if (self::isPublicPath($v)) {
            return Storage::disk('public')->exists($v) ? ['disk' => 'public', 'path' => $v] : null;
        }

        return null;
    }

    // Path pratinjau milik field $key kalau ada; selain itu null.
    public static function previewFor(int $articleId, string $key): ?string
    {
        $path = self::pathFor($articleId, $key);

        if ($path === null) {
            return null;
        }

        $preview = self::previewPath($path);

        return Storage::disk('local')->exists($preview) ? $preview : null;
    }

    /**
     * Samakan lokasi file dengan status harga artikel. Mengembalikan laporan per file.
     * $regenerate = true membuat ulang pratinjau (misalnya halaman pratinjau diubah).
     *
     * @return array<int, array{key:string,label:string,locked:bool,preview:string,pages:int,total:int,note:string}>
     */
    public static function sync(int $articleId, bool $regenerate = false): array
    {
        $ctx = self::load($articleId);

        if (! $ctx) {
            return [];
        }

        $product = ArticleProduct::where('article_id', $articleId)->first();
        $paid = $product && (int) $product->price > 0;
        $range = $paid ? (PdfPreview::normalize((string) $product->preview_range) ?? '1') : '';

        $values = $ctx['values'];
        $public = Storage::disk('public');
        $local = Storage::disk('local');

        $report = [];
        $written = [];   // salinan baru: dihapus lagi kalau database gagal diubah
        $cleanup = [];   // file lama: dihapus HANYA setelah database berhasil diubah
        $fresh = [];     // field yang barusan dipindah: pratinjau harus dibuat baru
        $changed = false;

        foreach (self::plan($values, $ctx['keys'], $paid) as $key => $action) {
            $path = $values[$key];
            $label = $ctx['labels'][$key] ?? $key;

            if ($action === 'to_premium') {
                $new = 'premium/' . Str::random(40) . '.' . self::ext($path);

                if (! self::copyAcross($public, $path, $local, $new)) {
                    $report[] = self::row($key, $label, false, 'failed', 'File tidak ditemukan di penyimpanan. Unggah ulang file di halaman Edit artikel.');

                    continue;
                }

                $written[] = [$local, $new];
                $cleanup[] = [$public, $path];
                $values[$key] = $new;
                $fresh[$key] = true;
                $changed = true;
            } elseif ($action === 'to_public') {
                $new = 'resources/' . Str::random(40) . '.' . self::ext($path);

                if (! self::copyAcross($local, $path, $public, $new)) {
                    $report[] = self::row($key, $label, true, 'failed', 'File premium tidak ditemukan di penyimpanan privat.');

                    continue;
                }

                $written[] = [$public, $new];
                $cleanup[] = [$local, $path];
                $cleanup[] = [$local, self::previewPath($path)];
                $values[$key] = $new;
                $changed = true;
                $report[] = self::row($key, $label, false, 'none', 'Artikel gratis: file dibuka kembali untuk umum.');
            }
        }

        if ($changed) {
            try {
                DB::table('articles')->where('id', $articleId)->update([
                    'field_values' => json_encode($values, JSON_UNESCAPED_UNICODE),
                ]);
            } catch (\Throwable $e) {
                foreach ($written as [$disk, $p]) {
                    $disk->delete($p);
                }

                throw $e;
            }

            foreach ($cleanup as [$disk, $p]) {
                $disk->delete($p);
            }
        }

        // Pratinjau dibuat setelah database beres, supaya kegagalan pemecah PDF tidak membatalkan pemindahan file.
        // File sudah terkunci di penyimpanan privat apa pun hasil pratinjaunya.
        if ($paid) {
            foreach ($ctx['keys'] as $key) {
                $v = $values[$key] ?? null;

                if (is_string($v) && self::isPremiumPath($v)) {
                    $report[] = self::ensurePreview($key, $ctx['labels'][$key] ?? $key, $v, $range, $regenerate || isset($fresh[$key]));
                }
            }
        }

        return $report;
    }

    /**
     * Ganti (atau isi) file sebuah field file langsung dari halaman harga.
     *
     * File baru ditulis langsung ke tempat yang benar: artikel berbayar ke penyimpanan privat
     * (tidak pernah sempat jadi link publik), artikel gratis ke disk publik. File lama baru dihapus
     * setelah database berhasil diubah. Untuk artikel berbayar, pratinjau dibuat ulang dari file baru.
     * $file harus sudah lolos validasi (jenis dan ukuran) di pemanggil.
     *
     * @param  \Illuminate\Http\UploadedFile  $file
     * @return array{key:string,label:string,locked:bool,preview:string,pages:int,total:int,note:string}
     */
    public static function replace(int $articleId, string $key, $file): array
    {
        $ctx = self::load($articleId);

        if (! $ctx || ! in_array($key, $ctx['keys'], true)) {
            throw new \InvalidArgumentException('Field file tidak ditemukan di artikel ini.');
        }

        $source = $file->getRealPath();

        if (! is_string($source) || ! is_file($source)) {
            throw new \RuntimeException('File unggahan tidak bisa dibaca.');
        }

        $product = ArticleProduct::where('article_id', $articleId)->first();
        $paid = $product && (int) $product->price > 0;
        $label = $ctx['labels'][$key] ?? $key;

        $disk = Storage::disk($paid ? 'local' : 'public');
        $new = ($paid ? 'premium/' : 'resources/') . Str::random(40) . '.' . self::ext((string) $file->getClientOriginalName());

        $stream = fopen($source, 'rb');

        if (! is_resource($stream)) {
            throw new \RuntimeException('File unggahan tidak bisa dibaca.');
        }

        try {
            $written = (bool) $disk->put($new, $stream);
        } finally {
            fclose($stream);
        }

        if (! $written) {
            throw new \RuntimeException('File gagal disimpan ke penyimpanan.');
        }

        $values = $ctx['values'];
        $old = $values[$key] ?? null;
        $values[$key] = $new;

        try {
            DB::table('articles')->where('id', $articleId)->update([
                'field_values' => json_encode($values, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            $disk->delete($new);

            throw $e;
        }

        // Database sudah berhasil: sekarang aman menghapus file lama (premium + pratinjaunya, atau file publik).
        if (is_string($old) && $old !== '') {
            if (self::isPremiumPath($old)) {
                self::delete($old);
            } elseif (self::isPublicPath($old)) {
                Storage::disk('public')->delete($old);
            }
        }

        if (! $paid) {
            return self::row($key, $label, false, 'none', 'File diganti. Artikel ini gratis, jadi file terbuka untuk umum.');
        }

        $range = PdfPreview::normalize((string) $product->preview_range) ?? '1';

        return self::ensurePreview($key, $label, $new, $range, true);
    }

    // Hapus file premium beserta pratinjaunya (dipakai saat artikel atau file dihapus).
    public static function delete(string $path): void
    {
        if (self::isPremiumPath($path)) {
            Storage::disk('local')->delete([$path, self::previewPath($path)]);
        }
    }

    private static function ensurePreview(string $key, string $label, string $premiumPath, string $range, bool $force): array
    {
        $local = Storage::disk('local');
        $preview = self::previewPath($premiumPath);

        if (strtolower(pathinfo($premiumPath, PATHINFO_EXTENSION)) !== 'pdf') {
            $local->delete($preview);

            return self::row($key, $label, true, 'none', 'Bukan PDF, jadi tidak ada pratinjau. File tetap terkunci sampai dibeli.');
        }

        if (! $force && $local->exists($preview)) {
            return self::row($key, $label, true, 'ok', 'Pratinjau sudah ada.');
        }

        $local->makeDirectory('previews');
        $result = PdfPreview::make($local->path($premiumPath), $local->path($preview), $range);

        if (! $result['ok']) {
            $local->delete($preview);

            return self::row($key, $label, true, 'failed', $result['message'], 0, $result['total']);
        }

        return self::row($key, $label, true, 'ok', 'Pratinjau dibuat.', $result['pages'], $result['total']);
    }

    private static function row(string $key, string $label, bool $locked, string $preview, string $note, int $pages = 0, int $total = 0): array
    {
        return compact('key', 'label', 'locked', 'preview', 'pages', 'total', 'note');
    }

    // Salin lewat stream (aman untuk file besar). True kalau berhasil.
    private static function copyAcross($from, string $fromPath, $to, string $toPath): bool
    {
        if (! $from->exists($fromPath)) {
            return false;
        }

        $stream = $from->readStream($fromPath);

        if (! is_resource($stream)) {
            return false;
        }

        try {
            return (bool) $to->put($toPath, $stream);
        } finally {
            fclose($stream);
        }
    }

    private static function ext(string $path): string
    {
        $ext = strtolower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo($path, PATHINFO_EXTENSION)) ?? '');

        return $ext !== '' ? substr($ext, 0, 5) : 'bin';
    }

    /** @return array{keys: array, labels: array, values: array}|null */
    private static function load(int $articleId): ?array
    {
        $row = DB::table('articles')->where('id', $articleId)->first(['id', 'category_id', 'field_values']);
        $category = $row ? Category::find($row->category_id) : null;

        if (! $category) {
            return null;
        }

        $defs = CategoryFieldSchema::for($category);
        $keys = CategoryFieldSchema::fileKeys($defs);

        if ($keys === []) {
            return null;
        }

        return [
            'keys' => $keys,
            'labels' => array_column($defs, 'label', 'key'),
            'values' => CategoryFieldSchema::values($row->field_values),
        ];
    }
}