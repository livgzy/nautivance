<?php

use App\Models\Article;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Detail Artikel')] class extends Component
{
    #[Locked]
    public Article $article;

    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    public function mount(Article $article): void
    {
        $this->article = $article->loadMissing(['category:id,name,slug', 'author:id,name']);
    }

    // ---------- Info konten (ASLI, dihitung dari isi artikel) ----------

    #[Computed]
    public function content(): array
    {
        $text = trim(html_entity_decode(strip_tags((string) $this->article->content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $words = $text === '' ? 0 : count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));

        return [
            'words' => $words,
            'chars' => mb_strlen($text),
            'read_minutes' => max(1, (int) ceil($words / 200)),
        ];
    }

    // ---------- Statistik (DATA CONTOH, belum terhubung ke pelacakan pengunjung) ----------
    // Angka dibuat deterministik dari id artikel supaya tampilan stabil saat di-refresh.
    // Nanti ganti isi method ini dengan query ke tabel statistik yang sebenarnya;
    // bentuk array yang dikembalikan boleh dipertahankan agar view tidak perlu diubah.
    #[Computed]
    public function stats(): array
    {
        $a = $this->article;

        // Artikel yang belum terbit belum punya pengunjung.
        if ($a->status !== 'published' || ! $a->published_at) {
            return ['live' => false];
        }

        // Pseudo-random sederhana (LCG) berbasis id artikel; tidak mengganggu RNG global PHP.
        $seed = ($a->id * 2654435761) & 0x7fffffff;
        $rnd = function () use (&$seed): float {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;

            return $seed / 0x7fffffff;
        };

        $publishedDay = $a->published_at->copy()->startOfDay();
        $ageDays = max(1, (int) $publishedDay->diffInDays(now()->startOfDay()) + 1);
        $base = 40 + $rnd() * 160;

        // 14 hari terakhir. Hari sebelum terbit = 0.
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = now()->startOfDay()->subDays($i);
            $value = $day->lt($publishedDay)
                ? 0
                : (int) round($base * (0.6 + $rnd() * 0.8) * max(0.35, 1 - ($publishedDay->diffInDays($day) * 0.03)));

            $daily[] = ['label' => $day->format('d M'), 'value' => $value];
        }

        $last7 = array_sum(array_column(array_slice($daily, 7), 'value'));
        $prev7 = array_sum(array_column(array_slice($daily, 0, 7), 'value'));
        $olderDays = max(0, $ageDays - 14);
        $views = array_sum(array_column($daily, 'value')) + (int) round($olderDays * $base * 0.5);

        $unique = (int) round($views * (0.68 + $rnd() * 0.12));
        $avgSeconds = (int) round(max(25, $this->content['words'] / 200 * 60 * (0.45 + $rnd() * 0.3)));

        return [
            'live' => true,
            'views' => $views,
            'unique' => $unique,
            'avg_seconds' => $avgSeconds,
            'completion' => (int) round(35 + $rnd() * 45),
            'shares' => (int) round($views * (0.01 + $rnd() * 0.04)),
            'trend' => $prev7 > 0 ? (int) round((($last7 - $prev7) / $prev7) * 100) : null,
            'daily' => $daily,
            'sources' => $this->split($rnd, ['Pencarian', 'Langsung', 'Media sosial', 'Situs lain']),
            'devices' => $this->split($rnd, ['Ponsel', 'Desktop', 'Tablet']),
        ];
    }

    // Membagi 100% ke beberapa label secara acak (jumlah selalu tepat 100), diurutkan dari terbesar.
    private function split(\Closure $rnd, array $labels): array
    {
        $weights = array_map(fn () => 0.5 + $rnd(), $labels);
        $total = array_sum($weights);
        $rows = [];
        $used = 0;

        foreach ($labels as $i => $label) {
            $pct = $i === array_key_last($labels) ? 100 - $used : (int) round($weights[$i] / $total * 100);
            $used += $pct;
            $rows[] = ['label' => $label, 'pct' => $pct];
        }

        usort($rows, fn ($x, $y) => $y['pct'] <=> $x['pct']);

        return $rows;
    }
};
?>

@php
    // URL gambar yang aman: http(s) atau path lokal. Skema lain (javascript:, data:) ditolak.
    $thumb = function (?string $path): ?string {
        if (blank($path)) {
            return null;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if (str_contains($path, '..') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            return null;
        }

        return str_starts_with($path, '/') ? $path : Storage::disk('public')->url($path);
    };

    $badge = match ($article->status) {
        'published' => 'bg-emerald-100 text-emerald-700',
        'draft' => 'bg-amber-100 text-amber-700',
        default => 'bg-slate-200 text-slate-600',
    };

    // Sesuaikan nama route daftar / edit / publik dengan project Anda. Tombol disembunyikan kalau route-nya belum ada.
    $backUrl = Route::has('admin.articles.index') ? route('admin.articles.index') : null;
    $editUrl = Route::has('admin.articles.edit') ? route('admin.articles.edit', $article) : null;
    $viewUrl = ($article->status === 'published' && Route::has('article.show')) ? route('article.show', $article->slug) : null;

    $s = $this->stats;
    $c = $this->content;
    $img = $thumb($article->thumbnail);
    $card = 'rounded-2xl border border-slate-200 bg-white p-4 sm:p-6';
    $dur = fn (int $sec) => intdiv($sec, 60) . ' mnt ' . str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT) . ' dtk';
@endphp

<div class="space-y-6">
    {{-- ===================== HEADER ===================== --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            @if($backUrl)
                <a href="{{ $backUrl }}" wire:navigate class="text-sm font-semibold text-[#0a3768] hover:underline">&larr; Semua artikel</a>
            @endif
            <h1 class="mt-2 break-words font-serif text-2xl font-bold leading-tight text-[#10243a] sm:text-3xl">
                @if($article->is_featured)<span class="mr-1 text-[#d7a72b]" title="Artikel unggulan" aria-label="Artikel unggulan">★</span>@endif{{ $article->title }}
            </h1>
            <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-slate-500">
                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $badge }}">{{ \Illuminate\Support\Str::ucfirst($article->status) }}</span>
                <span>{{ $article->category?->name ?? 'Tanpa kategori' }}</span>
                <span aria-hidden="true">·</span>
                <span>{{ $article->author?->name ?? 'Tanpa penulis' }}</span>
            </div>
        </div>

        <div class="flex shrink-0 flex-wrap gap-2">
            @if($viewUrl)
                <a href="{{ $viewUrl }}" target="_blank" rel="noopener noreferrer"
                   class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">Lihat di situs</a>
            @endif
            @if($editUrl)
                <a href="{{ $editUrl }}" wire:navigate
                   class="rounded-lg bg-[#d7a72b] px-4 py-2 text-sm font-extrabold text-[#10243a] transition hover:brightness-95">Edit</a>
            @endif
        </div>
    </div>

    {{-- ===================== STATISTIK ===================== --}}
    @if($s['live'])

        <section aria-labelledby="stat-title">
            <h2 id="stat-title" class="sr-only">Ringkasan statistik</h2>
            <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-5">
                @foreach([
                    ['Tayangan', number_format($s['views']), 'text-[#10243a]'],
                    ['Pengunjung unik', number_format($s['unique']), 'text-[#0a3768]'],
                    ['Rata-rata baca', $dur($s['avg_seconds']), 'text-emerald-600'],
                    ['Selesai dibaca', $s['completion'] . '%', 'text-amber-600'],
                    ['Dibagikan', number_format($s['shares']), 'text-[#8a6a0f]'],
                ] as [$label, $value, $color])
                    <div class="rounded-xl border border-slate-200 bg-white p-4 {{ $loop->first ? 'col-span-2 lg:col-span-1' : '' }}">
                        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $label }}</div>
                        <div class="mt-1 text-2xl font-bold tabular-nums {{ $color }}">{{ $value }}</div>
                        @if($loop->first && $s['trend'] !== null)
                            <div class="mt-1 text-xs font-semibold {{ $s['trend'] >= 0 ? 'text-emerald-600' : 'text-red-600' }}">
                                {{ $s['trend'] >= 0 ? '▲' : '▼' }} {{ abs($s['trend']) }}% dibanding 7 hari sebelumnya
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Grafik tayangan 14 hari --}}
        @php($max = max(1, max(array_column($s['daily'], 'value'))))
        <section class="{{ $card }}" aria-labelledby="chart-title">
            <h2 id="chart-title" class="font-serif text-lg font-bold text-[#10243a]">Tayangan 14 hari terakhir</h2>

            <div class="mt-4 flex h-44 items-end gap-1 sm:gap-2" role="img"
                 aria-label="Grafik batang tayangan harian. Tertinggi {{ number_format($max) }} tayangan.">
                @foreach($s['daily'] as $d)
                    <div class="group flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $d['label'] }}: {{ number_format($d['value']) }} tayangan">
                        <div class="w-full rounded-t {{ $d['value'] > 0 ? 'bg-[#0a3768] group-hover:bg-[#1474bd]' : 'bg-slate-200' }}"
                             style="height: {{ $d['value'] > 0 ? max(3, round($d['value'] / $max * 100)) : 1 }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-2 flex justify-between text-[11px] text-slate-400">
                <span>{{ $s['daily'][0]['label'] }}</span>
                <span>{{ $s['daily'][13]['label'] }}</span>
            </div>
        </section>

        {{-- Sumber trafik + perangkat --}}
        <div class="grid gap-6 lg:grid-cols-2">
            @foreach([
                ['Sumber trafik', $s['sources'], 'bg-[#0a3768]'],
                ['Perangkat', $s['devices'], 'bg-[#d7a72b]'],
            ] as [$heading, $rows, $color])
                <section class="{{ $card }}">
                    <h2 class="font-serif text-lg font-bold text-[#10243a]">{{ $heading }}</h2>
                    <ul class="mt-4 space-y-3">
                        @foreach($rows as $row)
                            <li>
                                <div class="mb-1 flex justify-between text-sm">
                                    <span class="font-semibold text-slate-700">{{ $row['label'] }}</span>
                                    <span class="tabular-nums text-slate-500">{{ $row['pct'] }}%</span>
                                </div>
                                <div class="h-2 overflow-hidden rounded-full bg-slate-100" role="presentation">
                                    <div class="h-full rounded-full {{ $color }}" style="width: {{ $row['pct'] }}%"></div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    @else
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-12 text-center">
            <p class="font-serif text-lg font-bold text-[#10243a]">Belum ada statistik</p>
            <p class="mt-1 text-sm text-slate-500">Statistik muncul setelah artikel berstatus Published. Status saat ini: {{ \Illuminate\Support\Str::ucfirst($article->status) }}.</p>
        </div>
    @endif

    {{-- ===================== INFO ARTIKEL ===================== --}}
    <div class="grid gap-6 lg:grid-cols-3">
        <section class="{{ $card }} lg:col-span-2">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">Pratinjau</h2>

            <div class="mt-4 flex flex-col gap-4 sm:flex-row">
                @if($img)
                    <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                         class="aspect-[3/2] w-full rounded-lg object-cover sm:w-56 sm:shrink-0">
                @else
                    <div class="aspect-[3/2] w-full rounded-lg bg-gradient-to-br from-[#0a3768] to-[#1474bd] sm:w-56 sm:shrink-0"></div>
                @endif

                <div class="min-w-0">
                    <p class="text-sm leading-relaxed text-slate-600">{{ $article->excerpt ?: 'Belum ada ringkasan.' }}</p>
                    <dl class="mt-4 grid grid-cols-3 gap-3 text-center">
                        @foreach([
                            ['Kata', number_format($c['words'])],
                            ['Karakter', number_format($c['chars'])],
                            ['Waktu baca', $c['read_minutes'] . ' mnt'],
                        ] as [$k, $v])
                            <div class="rounded-lg bg-slate-50 px-2 py-3">
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $k }}</dt>
                                <dd class="mt-0.5 text-lg font-bold tabular-nums text-[#10243a]">{{ $v }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </div>
        </section>

        <section class="{{ $card }}">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail</h2>
            <dl class="mt-4 divide-y divide-slate-100 text-sm">
                @foreach([
                    ['Slug', '/' . $article->slug],
                    ['Kategori', $article->category?->name ?? '—'],
                    ['Penulis', $article->author?->name ?? '—'],
                    ['Terbit', $article->published_at?->format('d M Y, H:i') ?? 'Belum terbit'],
                    ['Dibuat', $article->created_at?->format('d M Y, H:i') ?? '—'],
                    ['Diperbarui', $article->updated_at?->diffForHumans() ?? '—'],
                    ['Unggulan', $article->is_featured ? 'Ya' : 'Tidak'],
                ] as [$k, $v])
                    <div class="flex justify-between gap-4 py-2.5">
                        <dt class="shrink-0 text-slate-500">{{ $k }}</dt>
                        <dd class="min-w-0 break-words text-right font-semibold text-[#10243a]">{{ $v }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    </div>
</div>