<?php

use App\Models\Article;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Dashboard Admin — Nautivance')] class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    #[Computed]
    public function counts(): array
    {
        $byStatus = Article::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'published' => (int) ($byStatus['published'] ?? 0),
            'draft' => (int) ($byStatus['draft'] ?? 0),
            'archived' => (int) ($byStatus['archived'] ?? 0),
            'all' => (int) $byStatus->sum(),
            'categories' => Category::count(),
            'featuredArticles' => Article::where('is_featured', true)->count(),
            'featuredCategories' => Category::where('is_featured', true)->count(),
            'subscribers' => Schema::hasTable('newsletter_subscribers')
                ? DB::table('newsletter_subscribers')->count()
                : null,
        ];
    }

    // Jumlah artikel per kategori untuk grafik batang.
    #[Computed]
    public function perCategory()
    {
        return Category::query()
            ->withCount('articles')
            ->orderByDesc('articles_count')
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name']);
    }

    // Kolom `content` (longText) sengaja tidak diambil.
    #[Computed]
    public function recent()
    {
        return Article::query()
            ->with('category:id,name')
            ->select('id', 'category_id', 'title', 'status', 'created_at', 'published_at')
            ->latest()
            ->limit(6)
            ->get();
    }

    // Jumlah artikel terbit bulan ini dibanding bulan lalu.
    #[Computed]
    public function monthStats(): array
    {
        $startThis = now()->startOfMonth();
        $startLast = now()->subMonthNoOverflow()->startOfMonth();

        $this_ = Article::where('status', 'published')->where('published_at', '>=', $startThis)->count();
        $last = Article::where('status', 'published')
            ->where('published_at', '>=', $startLast)->where('published_at', '<', $startThis)->count();

        return ['this' => $this_, 'last' => $last, 'diff' => $this_ - $last];
    }

    // Artikel terbit per bulan, 6 bulan terakhir (dihitung di PHP supaya tidak bergantung fungsi tanggal MySQL).
    #[Computed]
    public function monthly(): array
    {
        $names = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $start = now()->startOfMonth()->subMonths(5);

        $counts = Article::where('status', 'published')
            ->where('published_at', '>=', $start)
            ->pluck('published_at')
            ->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('Y-m'))
            ->countBy();

        return collect(range(0, 5))->map(function ($i) use ($start, $names, $counts) {
            $m = $start->copy()->addMonths($i);

            return ['label' => $names[$m->month - 1], 'total' => (int) ($counts[$m->format('Y-m')] ?? 0)];
        })->all();
    }

    // Hal-hal yang perlu dibereskan admin; baris dengan jumlah 0 tidak ditampilkan.
    #[Computed]
    public function attention(): array
    {
        return [
            'staleDrafts' => Article::where('status', 'draft')->where('updated_at', '<', now()->subDays(14))->count(),
            'noThumb' => Article::where('status', 'published')
                ->where(fn ($q) => $q->whereNull('thumbnail')->orWhere('thumbnail', ''))->count(),
            'emptyCategories' => Category::doesntHave('articles')->count(),
        ];
    }

    #[Computed]
    public function topAuthors()
    {
        return Article::query()
            ->selectRaw('user_id, COUNT(*) as total')
            ->where('status', 'published')->whereNotNull('user_id')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->with('author:id,name')
            ->limit(5)
            ->get();
    }

    // Artikel unggulan yang benar-benar tampil di home (terbit), sesuai urutan.
    #[Computed]
    public function featuredList()
    {
        return Article::query()
            ->where('is_featured', true)->where('status', 'published')
            ->select('id', 'title', 'featured_order')
            ->orderBy('featured_order')->orderBy('id')
            ->limit(5)
            ->get();
    }

    #[Computed]
    public function drafts()
    {
        return Article::query()
            ->where('status', 'draft')
            ->select('id', 'title', 'updated_at')
            ->latest('updated_at')
            ->limit(5)
            ->get();
    }
};
?>

@php
    $card = 'rounded-2xl border border-slate-200 bg-white p-4 sm:p-5';
    $badge = [
        'published' => 'bg-emerald-50 text-emerald-700',
        'draft' => 'bg-amber-50 text-amber-700',
        'archived' => 'bg-slate-100 text-slate-600',
    ];
    $max = max(1, (int) $this->perCategory->max('articles_count'));
    $monthMax = max(1, max(array_column($this->monthly, 'total')));
    $attention = $this->attention;
    $attentionTotal = array_sum($attention);
    $diff = $this->monthStats['diff'];
@endphp

<div class="space-y-8">

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <h1 class="font-serif text-2xl font-bold text-[#10243a]">Dashboard</h1>
            <p class="text-sm text-slate-500">Halo, {{ auth()->user()->name }}. Ringkasan konten Nautivance.</p>
        </div>
        <div class="grid grid-cols-2 gap-2 sm:flex">
            <a href="{{ route('admin.articles.add') }}" wire:navigate class="rounded-lg bg-[#0a3768] px-4 text-center py-2.5 text-sm font-semibold text-white transition hover:bg-[#06254a]">+ Artikel</a>
            <a href="{{ route('admin.categories.index') }}" wire:navigate class="rounded-lg border border-slate-300 px-4 text-center py-2.5 text-sm font-semibold text-[#10243a] transition hover:bg-slate-50">+ Kategori</a>
        </div>
    </div>

    {{-- ===== KARTU STATISTIK ===== --}}
    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-4 {{ $this->counts['subscribers'] !== null ? 'lg:grid-cols-5' : '' }}">
        <div class="{{ $card }}">
            <dt class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Total artikel</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#10243a]">{{ number_format($this->counts['all']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Terbit</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-emerald-700">{{ number_format($this->counts['published']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Draft</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-amber-600">{{ number_format($this->counts['draft']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Kategori</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#0a3768]">{{ number_format($this->counts['categories']) }}</dd>
        </div>
        @if($this->counts['subscribers'] !== null)
            <div class="{{ $card }} col-span-2 sm:col-span-4 lg:col-span-1">
                <dt class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Pelanggan newsletter</dt>
                <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#1474bd]">{{ number_format($this->counts['subscribers']) }}</dd>
            </div>
        @endif
    </dl>

    {{-- ===== INFO TAMBAHAN ===== --}}
    <div class="grid gap-3 sm:grid-cols-3 sm:gap-4">
        <div class="{{ $card }}">
            <div class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Terbit bulan ini</div>
            <div class="mt-1 flex items-baseline gap-2">
                <span class="font-serif text-2xl font-bold text-[#10243a] sm:text-3xl">{{ number_format($this->monthStats['this']) }}</span>
                <span class="text-xs font-semibold {{ $diff > 0 ? 'text-emerald-600' : ($diff < 0 ? 'text-red-600' : 'text-slate-400') }}">
                    {{ $diff > 0 ? '▲ +' . $diff : ($diff < 0 ? '▼ ' . $diff : 'sama') }} dari bulan lalu
                </span>
            </div>
        </div>

        <div class="{{ $card }}">
            <div class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Unggulan di home</div>
            <div class="mt-1 font-serif text-2xl font-bold text-[#8a6a0f] sm:text-3xl">
                {{ $this->counts['featuredArticles'] }} <span class="font-sans text-sm font-semibold text-slate-500">artikel</span>
                · {{ $this->counts['featuredCategories'] }} <span class="font-sans text-sm font-semibold text-slate-500">kategori</span>
            </div>
        </div>

        <div class="{{ $card }}">
            <div class="text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs">Diarsipkan</div>
            <div class="mt-1 font-serif text-2xl font-bold text-slate-600 sm:text-3xl">{{ number_format($this->counts['archived']) }}</div>
        </div>
    </div>

    <div class="grid gap-4 sm:gap-6 lg:grid-cols-3">

        {{-- ===== ARTIKEL TERBARU ===== --}}
        <section class="{{ $card }} lg:col-span-2">
            <div class="mb-4 flex items-center justify-between gap-3">
                <h2 class="font-serif text-lg font-bold text-[#10243a]">Artikel terbaru</h2>
                <a href="{{ route('admin.articles.index') }}" wire:navigate class="shrink-0 text-sm font-semibold text-[#1474bd] hover:underline">Lihat semua</a>
            </div>

            @forelse($this->recent as $article)
                <div wire:key="recent-{{ $article->id }}" class="flex items-start justify-between gap-3 border-t border-slate-100 py-3 first:border-t-0">
                    <div class="min-w-0">
                        <p class="line-clamp-2 font-semibold text-[#10243a] sm:line-clamp-1">{{ $article->title }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">
                            {{ $article->category?->name ?? 'Tanpa kategori' }} · {{ $article->created_at->diffForHumans() }}
                        </p>
                    </div>
                    <span class="mt-0.5 shrink-0 rounded-full px-2.5 py-1 text-[11px] font-extrabold capitalize sm:text-xs {{ $badge[$article->status] ?? $badge['archived'] }}">{{ $article->status }}</span>
                </div>
            @empty
                <p class="py-8 text-center text-sm text-slate-400">Belum ada artikel. <a href="{{ route('admin.articles.add') }}" wire:navigate class="font-semibold text-[#1474bd] underline">Tulis yang pertama</a>.</p>
            @endforelse
        </section>

        {{-- ===== DRAFT BELUM SELESAI ===== --}}
        <section class="{{ $card }}">
            <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Draft belum selesai</h2>

            @forelse($this->drafts as $draft)
                <div wire:key="draft-{{ $draft->id }}" class="border-t border-slate-100 py-3 first:border-t-0">
                    <p class="line-clamp-2 font-semibold text-[#10243a] sm:line-clamp-1">{{ $draft->title }}</p>
                    <p class="text-xs text-slate-500">Diubah {{ $draft->updated_at->diffForHumans() }}</p>
                </div>
            @empty
                <p class="py-8 text-center text-sm text-slate-400">Tidak ada draft.</p>
            @endforelse
        </section>
    </div>

    {{-- ===== TERBIT PER BULAN + PERLU PERHATIAN ===== --}}
    <div class="grid gap-4 sm:gap-6 lg:grid-cols-3">
        <section class="{{ $card }} lg:col-span-2">
            <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Artikel terbit per bulan</h2>

            <div class="flex h-44 items-end gap-2 sm:gap-4" role="img"
                aria-label="Artikel terbit 6 bulan terakhir: {{ collect($this->monthly)->map(fn ($m) => $m['label'] . ' ' . $m['total'])->implode(', ') }}">
                @foreach($this->monthly as $m)
                    <div class="flex h-full flex-1 flex-col justify-end text-center" wire:key="mo-{{ $loop->index }}">
                        <span class="mb-1 text-xs font-semibold tabular-nums text-[#10243a]">{{ $m['total'] }}</span>
                        <div class="w-full rounded-t-md bg-gradient-to-t from-[#0a3768] to-[#1474bd]"
                            style="height: {{ $m['total'] === 0 ? 2 : max(6, round($m['total'] / $monthMax * 100)) }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-2 flex gap-2 sm:gap-4">
                @foreach($this->monthly as $m)
                    <span class="flex-1 text-center text-xs text-slate-500">{{ $m['label'] }}</span>
                @endforeach
            </div>
        </section>

        <section class="{{ $card }}">
            <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Perlu perhatian</h2>

            @if($attentionTotal === 0)
                <p class="py-6 text-center text-sm text-emerald-700">Semua beres. Tidak ada yang perlu ditindaklanjuti.</p>
            @else
                <ul class="space-y-3 text-sm">
                    @if($attention['staleDrafts'] > 0)
                        <li class="flex items-center justify-between gap-3">
                            <span class="text-slate-600">Draft belum disentuh lebih dari 14 hari</span>
                            <a href="{{ route('admin.articles.index', ['status' => 'draft']) }}" wire:navigate class="shrink-0 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-extrabold text-amber-700 hover:bg-amber-100">{{ $attention['staleDrafts'] }}</a>
                        </li>
                    @endif
                    @if($attention['noThumb'] > 0)
                        <li class="flex items-center justify-between gap-3">
                            <span class="text-slate-600">Artikel terbit tanpa thumbnail</span>
                            <a href="{{ route('admin.articles.index', ['status' => 'published']) }}" wire:navigate class="shrink-0 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-extrabold text-amber-700 hover:bg-amber-100">{{ $attention['noThumb'] }}</a>
                        </li>
                    @endif
                    @if($attention['emptyCategories'] > 0)
                        <li class="flex items-center justify-between gap-3">
                            <span class="text-slate-600">Kategori belum punya artikel</span>
                            <a href="{{ route('admin.categories.index') }}" wire:navigate class="shrink-0 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-extrabold text-amber-700 hover:bg-amber-100">{{ $attention['emptyCategories'] }}</a>
                        </li>
                    @endif
                </ul>
            @endif
        </section>
    </div>

    {{-- ===== PENULIS TERATAS + UNGGULAN DI HOME ===== --}}
    <div class="grid gap-4 sm:gap-6 lg:grid-cols-2">
        <section class="{{ $card }}">
            <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Penulis teratas</h2>

            @forelse($this->topAuthors as $row)
                <div wire:key="au-{{ $row->user_id }}" class="flex items-center justify-between gap-3 border-t border-slate-100 py-2.5 text-sm first:border-t-0">
                    <span class="flex min-w-0 items-center gap-3">
                        <span class="w-5 shrink-0 text-center font-bold tabular-nums text-slate-400">{{ $loop->iteration }}</span>
                        <span class="truncate font-semibold text-[#10243a]">{{ $row->author?->name ?? 'Pengguna dihapus' }}</span>
                    </span>
                    <span class="shrink-0 text-xs text-slate-500"><strong class="tabular-nums text-[#10243a]">{{ $row->total }}</strong> artikel terbit</span>
                </div>
            @empty
                <p class="py-6 text-center text-sm text-slate-400">Belum ada artikel terbit.</p>
            @endforelse
        </section>

        <section class="{{ $card }}">
            <div class="mb-4 flex items-center justify-between gap-3">
                <h2 class="font-serif text-lg font-bold text-[#10243a]">Unggulan di home</h2>
                @if(Route::has('admin.home.featured'))
                    <a href="{{ route('admin.home.featured') }}" wire:navigate class="shrink-0 text-sm font-semibold text-[#1474bd] hover:underline">Atur</a>
                @endif
            </div>

            @forelse($this->featuredList as $article)
                <div wire:key="fl-{{ $article->id }}" class="flex items-center gap-3 border-t border-slate-100 py-2.5 text-sm first:border-t-0">
                    <span class="w-5 shrink-0 text-center font-bold tabular-nums text-[#d7a72b]">{{ $loop->iteration }}</span>
                    <span class="line-clamp-1 font-semibold text-[#10243a]">{{ $article->title }}</span>
                </div>
            @empty
                <p class="py-6 text-center text-sm text-slate-400">Belum ada artikel unggulan yang terbit.</p>
            @endforelse
        </section>
    </div>

    {{-- ===== ARTIKEL PER KATEGORI ===== --}}
    <section class="{{ $card }}">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">Artikel per kategori</h2>
            <a href="{{ route('admin.categories.index') }}" wire:navigate class="shrink-0 text-sm font-semibold text-[#1474bd] hover:underline">Kelola kategori</a>
        </div>

        @forelse($this->perCategory as $category)
            <div wire:key="pc-{{ $category->id }}" class="grid grid-cols-[6.5rem_1fr_2rem] items-center gap-2 py-1.5 text-xs sm:grid-cols-[12rem_1fr_3rem] sm:gap-3 sm:text-sm">
                <span class="truncate text-slate-600">{{ $category->name }}</span>
                <div class="h-3 overflow-hidden rounded-full bg-slate-100" role="img" aria-label="{{ $category->name }}: {{ $category->articles_count }} artikel">
                    <div class="h-full rounded-full bg-gradient-to-r from-[#0a3768] to-[#1474bd]" style="width: {{ round($category->articles_count / $max * 100) }}%"></div>
                </div>
                <span class="text-right font-semibold tabular-nums text-[#10243a]">{{ $category->articles_count }}</span>
            </div>
        @empty
            <p class="py-6 text-center text-sm text-slate-400">Belum ada kategori.</p>
        @endforelse
    </section>
</div>