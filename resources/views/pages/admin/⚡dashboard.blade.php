<?php

use App\Models\Article;
use App\Models\Category;
use App\Support\PremiumFiles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Dashboard Admin — Nautivance')] class extends Component
{
    // Batas jumlah artikel berbayar yang diperiksa filenya per tampilan dashboard.
    private const HEALTH_LIMIT = 100;

    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    // ---------- Konten ----------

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

    // Harga artikel terbaru yang berbayar: article_id => harga. Kosong kalau fitur monetisasi belum dipasang.
    #[Computed]
    public function recentPrices(): array
    {
        if (! $this->shopEnabled) {
            return [];
        }

        return DB::table('article_products')
            ->whereIn('article_id', $this->recent->pluck('id')->all())
            ->pluck('price', 'article_id')
            ->map(fn ($p) => (int) $p)
            ->all();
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
        $start = now()->startOfMonth()->subMonths(5);

        $counts = Article::where('status', 'published')
            ->where('published_at', '>=', $start)
            ->pluck('published_at')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m'))
            ->countBy();

        return $this->sixMonths(fn (string $ym) => (int) ($counts[$ym] ?? 0));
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

    // ---------- Penjualan file (hanya kalau fitur monetisasi sudah dipasang) ----------

    #[Computed]
    public function shopEnabled(): bool
    {
        return Schema::hasTable('article_orders') && Schema::hasTable('article_products');
    }

    // Mode pembayaran yang sedang dipakai aplikasi. Hanya status; kunci tidak pernah ditampilkan.
    #[Computed]
    public function gateway(): array
    {
        return [
            'configured' => trim((string) config('services.midtrans.server_key')) !== '',
            'production' => (bool) config('services.midtrans.is_production'),
        ];
    }

    #[Computed]
    public function shop(): ?array
    {
        if (! $this->shopEnabled) {
            return null;
        }

        $byStatus = DB::table('article_orders')
            ->selectRaw('status, COUNT(*) as n, COALESCE(SUM(amount), 0) as total, COALESCE(SUM(download_count), 0) as downloads')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $paid = $byStatus->get('paid');
        $startThis = now()->startOfMonth();
        $startLast = now()->subMonthNoOverflow()->startOfMonth();

        $sum = fn ($from, $to = null) => (int) DB::table('article_orders')
            ->where('status', 'paid')
            ->where('paid_at', '>=', $from)
            ->when($to, fn ($q) => $q->where('paid_at', '<', $to))
            ->sum('amount');

        $this_ = $sum($startThis);
        $last = $sum($startLast, $startThis);

        return [
            'revenue' => (int) ($paid->total ?? 0),
            'paidOrders' => (int) ($paid->n ?? 0),
            'pendingOrders' => (int) ($byStatus->get('pending')->n ?? 0),
            'downloads' => (int) ($paid->downloads ?? 0),
            'revenueThis' => $this_,
            'revenueLast' => $last,
            'revenueDiff' => $this_ - $last,
            'products' => (int) DB::table('article_products')->count(),
            'productsLive' => (int) DB::table('article_products')
                ->join('articles', 'articles.id', '=', 'article_products.article_id')
                ->where('articles.status', 'published')
                ->count(),
        ];
    }

    // Pendapatan (pesanan lunas) per bulan, 6 bulan terakhir.
    #[Computed]
    public function revenueMonthly(): array
    {
        if (! $this->shopEnabled) {
            return [];
        }

        $start = now()->startOfMonth()->subMonths(5);

        $sums = DB::table('article_orders')
            ->where('status', 'paid')
            ->where('paid_at', '>=', $start)
            ->get(['paid_at', 'amount'])
            ->groupBy(fn ($o) => Carbon::parse($o->paid_at)->format('Y-m'))
            ->map(fn ($rows) => (int) $rows->sum('amount'));

        return $this->sixMonths(fn (string $ym) => (int) ($sums[$ym] ?? 0));
    }

    // Artikel paling banyak terjual.
    #[Computed]
    public function bestSellers(): array
    {
        if (! $this->shopEnabled) {
            return [];
        }

        return DB::table('article_orders')
            ->selectRaw('article_id, MAX(article_title) as title, COUNT(*) as sold, COALESCE(SUM(amount), 0) as revenue')
            ->where('status', 'paid')
            ->whereNotNull('article_id')
            ->groupBy('article_id')
            ->orderByDesc('sold')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['id' => (int) $r->article_id, 'title' => (string) $r->title, 'sold' => (int) $r->sold, 'revenue' => (int) $r->revenue])
            ->all();
    }

    // Pesanan terbaru. Email pembeli disamarkan; token akses dan data Snap tidak pernah diambil.
    #[Computed]
    public function recentOrders(): array
    {
        if (! $this->shopEnabled) {
            return [];
        }

        return DB::table('article_orders')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'article_title', 'buyer_email', 'amount', 'status', 'created_at'])
            ->map(fn ($o) => [
                'id' => (int) $o->id,
                'title' => (string) $o->article_title,
                'email' => $this->maskEmail((string) $o->buyer_email),
                'amount' => (int) $o->amount,
                'status' => (string) $o->status,
                'at' => Carbon::parse($o->created_at),
            ])
            ->all();
    }

    // Kondisi file artikel berbayar: hilang dari penyimpanan, masih terbuka untuk umum, PDF tanpa pratinjau, belum terbit.
    #[Computed]
    public function premiumHealth(): array
    {
        $out = ['missing' => 0, 'unlocked' => 0, 'noPreview' => 0, 'unpublished' => 0, 'checked' => 0, 'capped' => false];

        if (! $this->shopEnabled) {
            return $out;
        }

        $products = DB::table('article_products')
            ->join('articles', 'articles.id', '=', 'article_products.article_id')
            ->orderBy('article_products.id')
            ->limit(self::HEALTH_LIMIT + 1)
            ->get(['article_products.article_id as id', 'articles.status as status']);

        $out['capped'] = $products->count() > self::HEALTH_LIMIT;

        foreach ($products->take(self::HEALTH_LIMIT) as $p) {
            $out['checked']++;

            if ($p->status !== 'published') {
                $out['unpublished']++;
            }

            try {
                $files = PremiumFiles::files((int) $p->id);
            } catch (\Throwable) {
                continue;
            }

            $missing = $unlocked = $noPreview = false;

            foreach ($files as $f) {
                if ($f['missing'] ?? false) {
                    $missing = true;
                } elseif (! $f['premium']) {
                    $unlocked = true;
                } elseif ($f['ext'] === 'pdf' && ! $f['has_preview']) {
                    $noPreview = true;
                }
            }

            $out['missing'] += (int) $missing;
            $out['unlocked'] += (int) $unlocked;
            $out['noPreview'] += (int) $noPreview;
        }

        return $out;
    }

    // Hal-hal yang perlu dibereskan admin; baris dengan jumlah 0 tidak ditampilkan.
    // tone: red = berisiko (uang/file), amber = perlu dirapikan.
    #[Computed]
    public function attention(): array
    {
        $rows = [];
        $add = function (string $label, int $n, ?string $url, string $tone = 'amber') use (&$rows) {
            if ($n > 0) {
                $rows[] = ['label' => $label, 'n' => $n, 'url' => $url, 'tone' => $tone];
            }
        };

        $link = fn (string $name, array $params = []) => Route::has($name) ? route($name, $params) : null;
        $products = $link('admin.monetization.products');

        $health = $this->premiumHealth;

        $add('Artikel berbayar yang filenya masih terbuka untuk umum', $health['unlocked'], $products, 'red');
        $add('Artikel berbayar yang filenya hilang dari penyimpanan', $health['missing'], $products, 'red');
        $add('Artikel berbayar berisi PDF tanpa pratinjau', $health['noPreview'], $products);
        $add('Artikel berbayar yang belum terbit', $health['unpublished'], $products);

        $add('Draft belum disentuh lebih dari 14 hari',
            Article::where('status', 'draft')->where('updated_at', '<', now()->subDays(14))->count(),
            $link('admin.articles.index', ['status' => 'draft']));
        $add('Artikel terbit tanpa thumbnail',
            Article::where('status', 'published')->where(fn ($q) => $q->whereNull('thumbnail')->orWhere('thumbnail', ''))->count(),
            $link('admin.articles.index', ['status' => 'published']));
        $add('Kategori belum punya artikel', Category::doesntHave('articles')->count(), $link('admin.categories.index'));

        return $rows;
    }

    // ---------- Internal ----------

    // 6 bulan terakhir (termasuk bulan ini): [['label' => 'Jul', 'total' => ...], ...]
    private function sixMonths(callable $valueFor): array
    {
        $names = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $start = now()->startOfMonth()->subMonths(5);

        return collect(range(0, 5))->map(function ($i) use ($start, $names, $valueFor) {
            $m = $start->copy()->addMonths($i);

            return ['label' => $names[$m->month - 1], 'total' => $valueFor($m->format('Y-m'))];
        })->all();
    }

    // "ab***@gmail.com"
    private function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2) . '***' . ($domain !== '' ? '@' . $domain : '');
    }
};
?>

@php
    $card = 'rounded-2xl border border-slate-200 bg-white p-4 sm:p-5';
    $label = 'text-[11px] font-extrabold uppercase tracking-wide text-slate-500 sm:text-xs';
    $badge = [
        'published' => 'bg-emerald-50 text-emerald-700',
        'draft' => 'bg-amber-50 text-amber-700',
        'archived' => 'bg-slate-100 text-slate-600',
    ];
    $orderBadge = [
        'paid' => 'bg-emerald-50 text-emerald-700',
        'pending' => 'bg-amber-50 text-amber-700',
        'failed' => 'bg-red-50 text-red-700',
        'expired' => 'bg-slate-100 text-slate-600',
        'refunded' => 'bg-violet-50 text-violet-700',
    ];
    $orderLabel = [
        'paid' => 'Lunas',
        'pending' => 'Menunggu bayar',
        'failed' => 'Gagal',
        'expired' => 'Kedaluwarsa',
        'refunded' => 'Dikembalikan',
    ];
    $tone = [
        'red' => 'bg-red-50 text-red-700 hover:bg-red-100',
        'amber' => 'bg-amber-50 text-amber-700 hover:bg-amber-100',
    ];

    $rp = fn ($n) => 'Rp ' . number_format((int) $n, 0, ',', '.');
    // Angka ringkas untuk label grafik: 1.250.000 -> "1,3 jt", 25.000 -> "25 rb".
    $short = function ($n) {
        $n = (int) $n;
        if ($n >= 1000000) {
            return rtrim(rtrim(number_format($n / 1000000, 1, ',', '.'), '0'), ',') . ' jt';
        }
        if ($n >= 1000) {
            return round($n / 1000) . ' rb';
        }

        return (string) $n;
    };

    $max = max(1, (int) $this->perCategory->max('articles_count'));
    $monthMax = max(1, max(array_column($this->monthly, 'total')));
    $attention = $this->attention;
    $diff = $this->monthStats['diff'];

    $shop = $this->shop;
    $revenueMonthly = $this->revenueMonthly;
    $revenueMax = max(1, $revenueMonthly === [] ? 1 : max(array_column($revenueMonthly, 'total')));
    $revenueDiff = $shop['revenueDiff'] ?? 0;
    // $gateway = $this->gateway;
@endphp

<div class="space-y-8">

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <h1 class="font-serif text-2xl font-bold text-[#10243a]">Dashboard</h1>
            <p class="text-sm text-slate-500">Halo, {{ auth()->user()->name }}. Ringkasan konten dan penjualan Nautivance.</p>

            {{-- @if($shop)
                <p class="mt-2 inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-semibold {{ ! $gateway['configured'] ? 'border-amber-200 bg-amber-50 text-amber-800' : ($gateway['production'] ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-sky-200 bg-sky-50 text-sky-800') }}">
                    <span class="size-2 rounded-full {{ ! $gateway['configured'] ? 'bg-amber-500' : ($gateway['production'] ? 'bg-emerald-500' : 'bg-sky-500') }}" aria-hidden="true"></span>
                    @if(! $gateway['configured'])
                        Pembayaran: kunci Midtrans belum diisi
                    @elseif($gateway['production'])
                        Pembayaran: Midtrans mode produksi
                    @else
                        Pembayaran: Midtrans mode uji (sandbox), tidak memakai uang asli
                    @endif
                </p>
            @endif --}}
        </div>
        <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
            <a href="{{ route('admin.articles.add') }}" wire:navigate class="rounded-lg bg-[#0a3768] px-4 text-center py-2.5 text-sm font-semibold text-white transition hover:bg-[#06254a]">+ Artikel</a>
            <a href="{{ route('admin.categories.index') }}" wire:navigate class="rounded-lg border border-slate-300 px-4 text-center py-2.5 text-sm font-semibold text-[#10243a] transition hover:bg-slate-50">+ Kategori</a>
            @if($shop && Route::has('admin.monetization.products'))
                <a href="{{ route('admin.monetization.products') }}" wire:navigate class="rounded-lg border border-slate-300 px-4 text-center py-2.5 text-sm font-semibold text-[#10243a] transition hover:bg-slate-50">Harga file</a>
            @endif
            @if($shop && Route::has('admin.monetization.orders'))
                <a href="{{ route('admin.monetization.orders') }}" wire:navigate class="rounded-lg border border-slate-300 px-4 text-center py-2.5 text-sm font-semibold text-[#10243a] transition hover:bg-slate-50">Pesanan</a>
            @endif
        </div>
    </div>

    {{-- ===== KARTU STATISTIK KONTEN ===== --}}
    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-4 {{ $this->counts['subscribers'] !== null ? 'lg:grid-cols-5' : '' }}">
        <div class="{{ $card }}">
            <dt class="{{ $label }}">Total artikel</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#10243a]">{{ number_format($this->counts['all']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="{{ $label }}">Terbit</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-emerald-700">{{ number_format($this->counts['published']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="{{ $label }}">Draft</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-amber-600">{{ number_format($this->counts['draft']) }}</dd>
        </div>
        <div class="{{ $card }}">
            <dt class="{{ $label }}">Kategori</dt>
            <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#0a3768]">{{ number_format($this->counts['categories']) }}</dd>
        </div>
        @if($this->counts['subscribers'] !== null)
            <div class="{{ $card }} col-span-2 sm:col-span-4 lg:col-span-1">
                <dt class="{{ $label }}">Pelanggan newsletter</dt>
                <dd class="mt-1 font-serif text-2xl font-bold sm:text-3xl text-[#1474bd]">{{ number_format($this->counts['subscribers']) }}</dd>
            </div>
        @endif
    </dl>

    {{-- ===== KARTU STATISTIK PENJUALAN FILE ===== --}}
    @if($shop)
        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4 sm:gap-4">
            <div class="{{ $card }} col-span-2 sm:col-span-1">
                <dt class="{{ $label }}">Pendapatan (lunas)</dt>
                <dd class="mt-1 break-words font-serif text-2xl font-bold text-[#8a6a0f] sm:text-3xl">{{ $rp($shop['revenue']) }}</dd>
                <p class="mt-1 text-xs font-semibold {{ $revenueDiff > 0 ? 'text-emerald-600' : ($revenueDiff < 0 ? 'text-red-600' : 'text-slate-400') }}">
                    Bulan ini {{ $rp($shop['revenueThis']) }}
                    ({{ $revenueDiff > 0 ? '▲ +' . $rp($revenueDiff) : ($revenueDiff < 0 ? '▼ -' . $rp(abs($revenueDiff)) : 'sama dengan bulan lalu') }})
                </p>
            </div>
            <div class="{{ $card }}">
                <dt class="{{ $label }}">Pesanan lunas</dt>
                <dd class="mt-1 font-serif text-2xl font-bold text-emerald-700 sm:text-3xl">{{ number_format($shop['paidOrders']) }}</dd>
                <p class="mt-1 text-xs text-slate-500">{{ number_format($shop['pendingOrders']) }} menunggu pembayaran</p>
            </div>
            <div class="{{ $card }}">
                <dt class="{{ $label }}">Artikel berbayar</dt>
                <dd class="mt-1 font-serif text-2xl font-bold text-[#0a3768] sm:text-3xl">{{ number_format($shop['products']) }}</dd>
                <p class="mt-1 text-xs text-slate-500">{{ number_format($shop['productsLive']) }} sudah terbit</p>
            </div>
            <div class="{{ $card }}">
                <dt class="{{ $label }}">Unduhan file</dt>
                <dd class="mt-1 font-serif text-2xl font-bold text-[#1474bd] sm:text-3xl">{{ number_format($shop['downloads']) }}</dd>
                <p class="mt-1 text-xs text-slate-500">dari pesanan lunas</p>
            </div>
        </dl>
    @endif

    {{-- ===== INFO TAMBAHAN ===== --}}
    <div class="grid gap-3 sm:grid-cols-3 sm:gap-4">
        <div class="{{ $card }}">
            <div class="{{ $label }}">Terbit bulan ini</div>
            <div class="mt-1 flex flex-wrap items-baseline gap-x-2">
                <span class="font-serif text-2xl font-bold text-[#10243a] sm:text-3xl">{{ number_format($this->monthStats['this']) }}</span>
                <span class="text-xs font-semibold {{ $diff > 0 ? 'text-emerald-600' : ($diff < 0 ? 'text-red-600' : 'text-slate-400') }}">
                    {{ $diff > 0 ? '▲ +' . $diff : ($diff < 0 ? '▼ ' . $diff : 'sama') }} dari bulan lalu
                </span>
            </div>
        </div>

        <div class="{{ $card }}">
            <div class="{{ $label }}">Unggulan di home</div>
            <div class="mt-1 font-serif text-2xl font-bold text-[#8a6a0f] sm:text-3xl">
                {{ $this->counts['featuredArticles'] }} <span class="font-sans text-sm font-semibold text-slate-500">artikel</span>
                · {{ $this->counts['featuredCategories'] }} <span class="font-sans text-sm font-semibold text-slate-500">kategori</span>
            </div>
        </div>

        <div class="{{ $card }}">
            <div class="{{ $label }}">Diarsipkan</div>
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
                    <div class="mt-0.5 flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center">
                        @if(isset($this->recentPrices[$article->id]))
                            <span class="rounded-full bg-[#d7a72b]/20 px-2.5 py-1 text-[11px] font-extrabold text-[#7a5a00] sm:text-xs">{{ $rp($this->recentPrices[$article->id]) }}</span>
                        @endif
                        <span class="rounded-full px-2.5 py-1 text-[11px] font-extrabold capitalize sm:text-xs {{ $badge[$article->status] ?? $badge['archived'] }}">{{ $article->status }}</span>
                    </div>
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

            @if($attention === [])
                <p class="py-6 text-center text-sm text-emerald-700">Semua beres. Tidak ada yang perlu ditindaklanjuti.</p>
            @else
                <ul class="space-y-3 text-sm">
                    @foreach($attention as $row)
                        <li wire:key="att-{{ $loop->index }}" class="flex items-center justify-between gap-3">
                            <span class="min-w-0 text-slate-600">{{ $row['label'] }}</span>
                            @if($row['url'])
                                <a href="{{ $row['url'] }}" wire:navigate class="shrink-0 rounded-full px-2.5 py-1 text-xs font-extrabold {{ $tone[$row['tone']] ?? $tone['amber'] }}">{{ $row['n'] }}</a>
                            @else
                                <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-extrabold {{ $tone[$row['tone']] ?? $tone['amber'] }}">{{ $row['n'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if($this->premiumHealth['capped'])
                    <p class="mt-3 text-xs text-slate-400">Pemeriksaan file berbayar dibatasi pada {{ $this->premiumHealth['checked'] }} artikel pertama.</p>
                @endif
            @endif
        </section>
    </div>

    {{-- ===== PENJUALAN: PENDAPATAN PER BULAN + TERLARIS ===== --}}
    @if($shop)
        <div class="grid gap-4 sm:gap-6 lg:grid-cols-3">
            <section class="{{ $card }} lg:col-span-2">
                <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Pendapatan per bulan</h2>

                <div class="flex h-44 items-end gap-2 sm:gap-4" role="img"
                    aria-label="Pendapatan 6 bulan terakhir: {{ collect($revenueMonthly)->map(fn ($m) => $m['label'] . ' ' . $rp($m['total']))->implode(', ') }}">
                    @foreach($revenueMonthly as $m)
                        <div class="flex h-full min-w-0 flex-1 flex-col justify-end text-center" wire:key="rv-{{ $loop->index }}">
                            <span class="mb-1 truncate text-[10px] font-semibold tabular-nums text-[#10243a] sm:text-xs">{{ $m['total'] === 0 ? '0' : $short($m['total']) }}</span>
                            <div class="w-full rounded-t-md bg-gradient-to-t from-[#8a6a0f] to-[#d7a72b]"
                                style="height: {{ $m['total'] === 0 ? 2 : max(6, round($m['total'] / $revenueMax * 100)) }}%"></div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-2 flex gap-2 sm:gap-4">
                    @foreach($revenueMonthly as $m)
                        <span class="flex-1 text-center text-xs text-slate-500">{{ $m['label'] }}</span>
                    @endforeach
                </div>

                @if($shop['paidOrders'] === 0)
                    <p class="mt-3 text-center text-xs text-slate-400">Belum ada pesanan lunas.</p>
                @endif
            </section>

            <section class="{{ $card }}">
                <h2 class="mb-4 font-serif text-lg font-bold text-[#10243a]">Artikel terlaris</h2>

                @forelse($this->bestSellers as $row)
                    <div wire:key="bs-{{ $row['id'] }}" class="flex items-center justify-between gap-3 border-t border-slate-100 py-2.5 text-sm first:border-t-0">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="w-5 shrink-0 text-center font-bold tabular-nums text-[#d7a72b]">{{ $loop->iteration }}</span>
                            <span class="line-clamp-1 font-semibold text-[#10243a]">{{ $row['title'] }}</span>
                        </span>
                        <span class="shrink-0 text-right text-xs text-slate-500">
                            <strong class="tabular-nums text-[#10243a]">{{ $row['sold'] }}</strong> terjual
                            <span class="block">{{ $rp($row['revenue']) }}</span>
                        </span>
                    </div>
                @empty
                    <p class="py-6 text-center text-sm text-slate-400">Belum ada penjualan.</p>
                @endforelse
            </section>
        </div>

        {{-- ===== PESANAN TERBARU ===== --}}
        <section class="{{ $card }}">
            <div class="mb-4 flex items-center justify-between gap-3">
                <h2 class="font-serif text-lg font-bold text-[#10243a]">Pesanan terbaru</h2>
                @if(Route::has('admin.monetization.orders'))
                    <a href="{{ route('admin.monetization.orders') }}" wire:navigate class="shrink-0 text-sm font-semibold text-[#1474bd] hover:underline">Lihat semua</a>
                @endif
            </div>

            @forelse($this->recentOrders as $o)
                <div wire:key="ord-{{ $o['id'] }}" class="flex items-start justify-between gap-3 border-t border-slate-100 py-3 first:border-t-0">
                    <div class="min-w-0">
                        <p class="line-clamp-2 font-semibold text-[#10243a] sm:line-clamp-1">{{ $o['title'] }}</p>
                        <p class="mt-0.5 break-all text-xs text-slate-500">{{ $o['email'] }} · {{ $o['at']->diffForHumans() }}</p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-1">
                        <span class="text-sm font-bold tabular-nums text-[#10243a]">{{ $rp($o['amount']) }}</span>
                        <span class="rounded-full px-2.5 py-1 text-[11px] font-extrabold sm:text-xs {{ $orderBadge[$o['status']] ?? $orderBadge['expired'] }}">{{ $orderLabel[$o['status']] ?? $o['status'] }}</span>
                    </div>
                </div>
            @empty
                <p class="py-8 text-center text-sm text-slate-400">Belum ada pesanan.</p>
            @endforelse
        </section>
    @endif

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