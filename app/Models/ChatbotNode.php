<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\HtmlString;

class ChatbotNode extends Model
{
    public const DEFAULT_GREETING = 'Halo! Saya asisten Nautivance. Silakan pilih topik yang ingin kamu ketahui.';

    protected $fillable = ['parent_id', 'label', 'answer', 'sort_order'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    // Akar percakapan (hanya membaca). Null kalau seeder belum dijalankan.
    public static function root(): ?self
    {
        return static::whereNull('parent_id')->oldest('id')->first();
    }

    // Dipakai halaman admin: membuat akar kalau belum ada.
    public static function ensureRoot(): self
    {
        return static::root() ?? static::create([
            'parent_id' => null,
            'label' => 'Menu utama',
            'answer' => self::DEFAULT_GREETING,
            'sort_order' => 0,
        ]);
    }

    /**
     * ID pilihan yang boleh tampil ke pengunjung, sebagai ['id' => true].
     * Sebuah pilihan tampil kalau jawabannya terisi, atau kalau di bawahnya masih ada
     * sub-pilihan yang tampil (supaya pilihan pengelompokan tanpa jawaban tetap bisa dibuka).
     * Pilihan tanpa jawaban dan tanpa sub-pilihan yang tampil disembunyikan.
     */
    public static function visibleIds(int $rootId): array
    {
        $byParent = [];

        foreach (static::query()->whereNotNull('parent_id')->get(['id', 'parent_id', 'answer']) as $n) {
            $byParent[(int) $n->parent_id][] = ['id' => (int) $n->id, 'filled' => trim((string) $n->answer) !== ''];
        }

        $visible = [];

        $walk = function (int $parentId, int $depth) use (&$walk, &$visible, $byParent): bool {
            $any = false;

            foreach ($byParent[$parentId] ?? [] as $n) {
                $hasVisibleKids = $depth < 50 && $walk($n['id'], $depth + 1);

                if ($n['filled'] || $hasVisibleKids) {
                    $visible[$n['id']] = true;
                    $any = true;
                }
            }

            return $any;
        };

        $walk($rootId, 0);

        return $visible;
    }

    /**
     * Ubah teks jawaban menjadi HTML aman.
     * - Semua teks di-escape dulu, jadi tag HTML yang diketik admin tampil sebagai teks.
     * - Hanya URL http(s):// dan path situs yang diawali /category, /categories, /trending,
     *   /search, /article, atau /about yang dijadikan link. javascript: dan skema lain tidak pernah menjadi link.
     * - Baris baru dipertahankan lewat CSS (whitespace-pre-line) di tampilan.
     */
    public static function linkify(?string $text): HtmlString
    {
        $safe = e((string) $text);

        $pattern = '~(?<![\w/.@-])(https?://[^\s<]+|/(?:category|categories|trending|search|article|about)(?![\w-])[^\s<]*)~u';

        $html = preg_replace_callback($pattern, function (array $m): string {
            $url = $m[1];
            $tail = '';

            if (preg_match('~[.,;:!?)\]]+$~', $url, $t)) {
                $tail = $t[0];
                $url = substr($url, 0, -strlen($tail));
            }

            if ($url === '' || $url === '/') {
                return $m[0];
            }

            $external = str_starts_with($url, 'http');
            $attrs = $external ? ' target="_blank" rel="noopener noreferrer nofollow"' : '';

            return '<a href="' . $url . '" class="font-semibold text-[#1474bd] underline break-all"' . $attrs . '>' . $url . '</a>' . $tail;
        }, $safe);

        return new HtmlString($html ?? $safe);
    }
}