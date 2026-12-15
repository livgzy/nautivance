<?php

namespace App\Support;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Definisi "field tambahan" per kategori.
 *
 * Semua kategori diperlakukan sama: tidak ada tabel detail per jenis artikel.
 * Definisinya disimpan di kolom JSON categories.field_schema, diatur admin di halaman Kategori.
 * Isinya (nilai) disimpan di kolom JSON articles.field_values (key => nilai) dan diisi di form artikel.
 *
 * Satu field = ['id', 'key', 'label', 'type', 'required', 'options', 'help'].
 *  - id   : penanda tetap (8 karakter). Tetap sama walau key/label diubah, dipakai untuk memindahkan isi lama.
 *  - key  : nama kolom di JSON nilai, huruf kecil/angka/garis bawah (contoh: company_name).
 *  - type : salah satu dari TYPES. Tidak bisa diubah setelah field dibuat.
 */
final class CategoryFieldSchema
{
    public const TYPES = [
        'text' => 'Teks pendek',
        'textarea' => 'Teks panjang',
        'number' => 'Angka',
        'date' => 'Tanggal',
        'url' => 'Link (URL)',
        'select' => 'Pilihan',
        'file' => 'File',
    ];

    // Jenis 'file': nilainya berupa path file di disk publik (folder resources/).
    public const FILE_MIMES = 'pdf,doc,docx,xls,xlsx,ppt,pptx,zip';
    public const FILE_MAX_KB = 10240;

    public const MAX_FIELDS = 30;
    public const MAX_OPTIONS = 30;
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,49}$/';

    // false kalau salah satu kolom belum ditambahkan ke database: categories.field_schema dan articles.field_values.
    public static function columnExists(): bool
    {
        return Schema::hasColumn('categories', 'field_schema') && Schema::hasColumn('articles', 'field_values');
    }

    // Nilai tersimpan satu artikel: key => nilai (kosong kalau belum ada). Untuk halaman publik / detail.
    public static function valuesOf(int $articleId): array
    {
        return self::values(DB::table('articles')->where('id', $articleId)->value('field_values'));
    }

    // Nilai field artikel dari array (cast) atau JSON string; selalu dikembalikan sebagai array.
    public static function values(mixed $raw): array
    {
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($raw) ? $raw : [];
    }

    // Nilai yang siap ditulis ke articles.field_values: kosong = NULL. Kalau model Article belum memakai cast array
    // untuk kolom ini, nilainya diubah ke JSON string supaya tidak tersimpan sebagai "Array".
    public static function toStorage(Model $article, array $values): array|string|null
    {
        if ($values === []) {
            return null;
        }

        return $article->hasCast('field_values') ? $values : json_encode($values, JSON_UNESCAPED_UNICODE);
    }

    // Key semua field berjenis file.
    public static function fileKeys(array $defs): array
    {
        return array_values(array_column(array_filter($defs, fn ($d) => $d['type'] === 'file'), 'key'));
    }

    // Definisi field milik satu kategori (sudah dirapikan; baris yang rusak dilewati).
    public static function for(Category $category): array
    {
        // getAttributes(): aman walau kolom belum ada / model memakai mode strict.
        return self::parse($category->getAttributes()['field_schema'] ?? null);
    }

    // Menerima array atau JSON string.
    public static function parse(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $seen = [];

        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $row['id'] ?? null;
            $key = $row['key'] ?? null;
            $label = $row['label'] ?? null;
            $type = $row['type'] ?? null;

            if (! is_string($id) || ! preg_match('/^[a-z0-9]{8}$/', $id)
                || ! is_string($key) || ! preg_match(self::KEY_PATTERN, $key)
                || ! is_string($label) || trim($label) === ''
                || ! is_string($type) || ! isset(self::TYPES[$type])
                || isset($seen[$id]) || isset($seen['k:' . $key])) {
                continue;
            }

            $seen[$id] = true;
            $seen['k:' . $key] = true;

            $options = null;
            if ($type === 'select') {
                $options = array_values(array_filter(
                    array_map(fn ($o) => is_string($o) ? trim($o) : '', (array) ($row['options'] ?? [])),
                    fn ($o) => $o !== '',
                ));
            }

            $help = isset($row['help']) && is_string($row['help']) && trim($row['help']) !== '' ? trim($row['help']) : null;

            $out[] = [
                'id' => $id,
                'key' => $key,
                'label' => trim($label),
                'type' => $type,
                'required' => (bool) ($row['required'] ?? false),
                'options' => $options,
                'help' => $help,
            ];
        }

        return $out;
    }

    // "Link Pendaftaran" -> "link_pendaftaran". Hasil selalu cocok dengan KEY_PATTERN, atau '' kalau tidak bisa dibuat.
    public static function makeKey(string $label): string
    {
        $key = Str::slug($label, '_');

        if ($key === '') {
            return '';
        }

        if (! ctype_alpha($key[0])) {
            $key = 'f_' . $key;
        }

        return substr($key, 0, 50);
    }

    // Teks "satu pilihan per baris" -> array pilihan unik.
    public static function options(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];

        return array_values(array_unique(array_filter(
            array_map('trim', $lines),
            fn ($line) => $line !== '',
        )));
    }

    // Aturan validasi nilai field. $current = nilai tersimpan, supaya pilihan lama yang sudah dihapus dari daftar tidak memblokir simpan.
    public static function rules(array $defs, string $prefix = 'customValues', array $current = []): array
    {
        $rules = [];

        foreach ($defs as $d) {
            if ($d['type'] === 'file') {
                continue; // file divalidasi lewat fileRules()
            }

            $req = $d['required'] ? 'required' : 'nullable';

            $rules["$prefix.{$d['key']}"] = match ($d['type']) {
                'textarea' => [$req, 'string', 'max:5000'],
                'number' => [$req, 'numeric', 'between:-999999999999,999999999999'],
                'date' => [$req, 'date_format:Y-m-d'],
                'url' => [$req, 'url:http,https', 'max:500'],
                'select' => [$req, Rule::in(array_values(array_filter(
                    [...($d['options'] ?? []), $current[$d['key']] ?? null],
                    fn ($v) => is_string($v) && $v !== '',
                )))],
                default => [$req, 'string', 'max:255'],
            };
        }

        return $rules;
    }

    // Aturan untuk field berjenis file. $existing = key => path file yang sudah tersimpan; $clear = key => true kalau akan dihapus.
    // Field wajib hanya menuntut unggahan kalau belum ada file tersimpan (atau file lamanya akan dihapus).
    public static function fileRules(array $defs, string $prefix = 'uploads', array $existing = [], array $clear = []): array
    {
        $rules = [];

        foreach ($defs as $d) {
            if ($d['type'] !== 'file') {
                continue;
            }

            $needs = $d['required'] && (empty($existing[$d['key']]) || ! empty($clear[$d['key']]));

            $rules["$prefix.{$d['key']}"] = [
                $needs ? 'required' : 'nullable',
                'file',
                'mimes:' . self::FILE_MIMES,
                'max:' . self::FILE_MAX_KB,
            ];
        }

        return $rules;
    }

    public static function messages(string $prefix = 'customValues', string $filePrefix = 'uploads'): array
    {
        return [
            "$filePrefix.*.required" => ':attribute wajib diunggah.',
            "$filePrefix.*.mimes" => ':attribute harus berupa PDF, Word, Excel, PowerPoint, atau ZIP.',
            "$filePrefix.*.max" => ':attribute maksimal 10 MB.',
            "$prefix.*.required" => ':attribute wajib diisi.',
            "$prefix.*.url" => ':attribute harus diawali http:// atau https://.',
            "$prefix.*.in" => 'Pilihan :attribute tidak valid.',
            "$prefix.*.numeric" => ':attribute harus berupa angka.',
            "$prefix.*.between" => ':attribute di luar rentang yang diizinkan.',
            "$prefix.*.date_format" => ':attribute harus berupa tanggal yang valid.',
        ];
    }

    public static function labels(array $defs, string $prefix = 'customValues', string $filePrefix = 'uploads'): array
    {
        $names = [];

        foreach ($defs as $d) {
            $names[($d['type'] === 'file' ? $filePrefix : $prefix) . ".{$d['key']}"] = Str::lower($d['label']);
        }

        return $names;
    }

    // Field yang terisi untuk ditampilkan di halaman publik/detail, urut sesuai definisi kategori.
    // Item: key, label, type, value (teks, tetap harus di-escape saat dirender), url (hanya jenis url/file, sudah divalidasi), wide.
    // Link dengan skema selain http/https dan path file yang mencurigakan dibuang.
    public static function present(array $defs, array $values): array
    {
        $out = [];

        foreach ($defs as $d) {
            $v = $values[$d['key']] ?? null;

            if (! is_scalar($v) || trim((string) $v) === '') {
                continue;
            }

            $v = trim((string) $v);
            $item = ['key' => $d['key'], 'label' => $d['label'], 'type' => $d['type'], 'value' => $v, 'url' => null, 'wide' => false];

            switch ($d['type']) {
                case 'url':
                    if (! preg_match('#^https?://#i', $v) || ! filter_var($v, FILTER_VALIDATE_URL)) {
                        continue 2;
                    }

                    $item['url'] = $v;
                    break;

                case 'file':
                    if (! preg_match('#^resources/[A-Za-z0-9._/ -]+$#', $v) || str_contains($v, '..')) {
                        continue 2;
                    }

                    /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
                    $disk = Storage::disk('public');
                    $item['url'] = $disk->url($v);
                    $item['value'] = strtoupper(pathinfo($v, PATHINFO_EXTENSION));
                    break;

                case 'date':
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
                    $item['value'] = $date ? $date->format('d M Y') : $v;
                    break;

                case 'textarea':
                    $item['wide'] = true;
                    break;
            }

            $out[] = $item;
        }

        return $out;
    }

    // Hanya key yang ada di definisi yang diambil (key lain dari browser diabaikan); nilai kosong dibuang.
    public static function clean(array $defs, array $input): array
    {
        $out = [];

        foreach ($defs as $d) {
            if ($d['type'] === 'file') {
                continue; // nilai file (path) hanya ditulis server setelah unggahan berhasil
            }

            $v = $input[$d['key']] ?? null;

            if (! is_scalar($v)) {
                continue;
            }

            $v = trim((string) $v);

            if ($v !== '') {
                $out[$d['key']] = $v;
            }
        }

        return $out;
    }
}