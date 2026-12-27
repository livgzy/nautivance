<?php

use App\Models\Article;
use App\Models\Category;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Nautivance — Advance Your Maritime Career')] class extends Component {
    public string $email = '';

    // Kategori unggulan sesuai urutan admin. Kalau belum ada yang diunggulkan, tampil 6 kategori pertama (urut nama).
    #[Computed]
    public function categories()
    {
        $columns = ['id', 'name', 'slug', 'description', 'is_featured', 'featured_order'];
        $base = fn () => Category::query()
            ->withCount(['articles as published_count' => fn ($q) => $q->where('status', 'published')]);

        $featured = $base()->where('is_featured', true)
            ->orderBy('featured_order')->orderBy('name')
            ->limit(6)->get($columns);

        return $featured->isNotEmpty()
            ? $featured
            : $base()->orderBy('name')->limit(6)->get($columns);
    }

    // Artikel unggulan (terbit, sesuai urutan admin). Kalau admin belum memilih, pakai yang terbaru.
    // Kolom `content` tidak diambil.
    #[Computed]
    public function featured()
    {
        $base = Article::query()
            ->with('category:id,name,slug')
            ->where('status', 'published')
            ->select('id', 'category_id', 'title', 'slug', 'excerpt', 'thumbnail', 'published_at');

        $featured = (clone $base)->where('is_featured', true)
            ->orderBy('featured_order')->orderBy('id')
            ->limit(7)->get();

        return $featured->isNotEmpty()
            ? $featured
            : (clone $base)->latest('published_at')->limit(7)->get();
    }

    // Artikel berbayar (punya harga di halaman Monetisasi) yang sudah terbit, terbaru dulu.
    // Kosong kalau fitur monetisasi belum dipasang.
    #[Computed]
    public function premium()
    {
        if (! Schema::hasTable('article_products')) {
            return collect();
        }

        return Article::query()
            ->join('article_products', 'article_products.article_id', '=', 'articles.id')
            ->with('category:id,name,slug')
            ->where('articles.status', 'published')
            ->select(
                'articles.id', 'articles.category_id', 'articles.title', 'articles.slug', 'articles.excerpt', 'articles.published_at',
                'article_products.price', 'article_products.preview_range'
            )
            ->orderByDesc('articles.published_at')
            ->limit(4)
            ->get();
    }

    #[Computed]
    public function latest()
    {
        if (! Schema::hasTable('articles')) {
            return collect();
        }

        $featuredIds = $this->featured->pluck('id')->all();

        return Article::query()
            ->with('category:id,name,slug')
            ->where('status', 'published')
            ->when($featuredIds, fn ($q) => $q->whereNotIn('id', $featuredIds))
            ->select('id', 'category_id', 'title', 'slug', 'excerpt', 'thumbnail', 'published_at')
            ->latest('published_at')
            ->limit(6)
            ->get();
    }
};
?>

@php
    // URL gambar yang aman: http(s) atau path lokal. Skema lain (javascript:, data:) ditolak.
    // Closure di view (bukan method publik) supaya tidak bisa dipanggil dari browser.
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

        return str_starts_with($path, '/') ? $path : \Illuminate\Support\Facades\Storage::disk('public')->url($path);
    };

    $articleUrl = fn ($article) => Route::has('article.show') ? route('article.show', $article->slug) : '#';

    // Tanggal terbit tanpa bergantung locale aplikasi: ['day' => '26', 'mon' => 'Des', 'year' => '2026'].
    $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $stamp = fn ($article) => $article->published_at
        ? ['day' => $article->published_at->format('d'), 'mon' => $months[$article->published_at->month - 1], 'year' => $article->published_at->format('Y')]
        : null;

    $categoriesPage = collect(['categories.index', 'categories'])->first(fn ($name) => Route::has($name));
    $categoriesPage = $categoriesPage ? route($categoriesPage) : null;

    $categories = $this->categories;
    $featured = $this->featured;
    $latest = $this->latest;
    $premium = $this->premium;

    $lead = $featured->first();
    $log = $featured->slice(1)->take(5)->values();

    // Slider di hero: maksimal 5 berita unggulan. Gambar dirender server-side, data teks dipakai Alpine.
    $slides = $featured->take(5)->values();
    $heroItems = $slides->map(fn ($article) => [
        'title' => $article->title,
        'category' => $article->category?->name ?? 'Maritime',
        'url' => $articleUrl($article),
    ])->all();

    $primaryHref = $categories->isNotEmpty() ? '#categories' : '#journal';
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#f1c84a]';
@endphp

<div class="home-page overflow-x-clip bg-mist leading-[1.6] text-ink">
    <style>
        [x-cloak] { display: none !important; }
        @keyframes nv-drift { from { transform: scale(1.04); } to { transform: scale(1.14) translate(-1.5%, -1%); } }
        @keyframes nv-float { 0%, 100% { transform: translateY(0) rotate(var(--r, 0deg)); } 50% { transform: translateY(-10px) rotate(var(--r, 0deg)); } }
        .nv-drift { animation: nv-drift 20s ease-in-out infinite alternate; }
        .nv-float { animation: nv-float 7s ease-in-out infinite; }
        @media (prefers-reduced-motion: reduce) { .nv-drift, .nv-float { animation: none; } }
    </style>

    {{-- Filter riak untuk garis kontur kedalaman laut (dipakai di hero dan bagian premium). --}}
    <svg width="0" height="0" class="absolute" aria-hidden="true" focusable="false">
        <defs>
            <filter id="nv-wobble" x="-10%" y="-10%" width="120%" height="120%">
                <feTurbulence type="fractalNoise" baseFrequency="0.011" numOctaves="2" seed="7" result="noise" />
                <feDisplacementMap in="SourceGraphic" in2="noise" scale="90" />
            </filter>
        </defs>
    </svg>

    <main>
        {{-- ===== HERO: sampul + berita unggulan bergilir ===== --}}
        <section
            class="relative isolate flex min-h-[680px] flex-col overflow-hidden bg-[#041b36] text-white lg:min-h-[min(100svh,860px)]"
            @if(count($heroItems) > 0)
                x-data="{
                    i: 0,
                    n: {{ count($heroItems) }},
                    items: @js($heroItems),
                    paused: false,
                    timer: null,
                    reduce: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                    go(k) { this.i = (k + this.n) % this.n },
                    next() { this.go(this.i + 1) },
                    prev() { this.go(this.i - 1) },
                    start() { if (this.n > 1 && !this.reduce) this.timer = setInterval(() => { if (!this.paused) this.next() }, 6500) },
                    destroy() { clearInterval(this.timer) },
                }"
                x-init="start()"
                @mouseenter="paused = true" @mouseleave="paused = false"
                @focusin="paused = true" @focusout="paused = false"
                @keydown.left="prev()" @keydown.right="next()"
                aria-roledescription="carousel" aria-label="Berita unggulan"
            @endif
        >
            {{-- Foto berita unggulan, diseragamkan jadi biru supaya thumbnail apa pun cocok dengan warna Nautivance --}}
            @foreach($slides as $k => $article)
                <div class="absolute inset-0 -z-10 overflow-hidden transition-opacity duration-[1400ms] {{ $k === 0 ? 'opacity-100' : 'opacity-0' }}"
                    @if(count($heroItems) > 0) :class="{ 'opacity-100': i === {{ $k }}, 'opacity-0': i !== {{ $k }} }" @endif
                    role="group" aria-roledescription="slide" aria-label="{{ $k + 1 }} dari {{ $slides->count() }}">
                    @if($img = $thumb($article->thumbnail))
                        <img src="{{ $img }}" alt="" referrerpolicy="no-referrer" @if($k > 0) loading="lazy" @endif
                            class="nv-drift h-full w-full object-cover grayscale contrast-125">
                    @else
                        <div class="h-full w-full bg-[linear-gradient(135deg,#0a3768,#0e78b8)]"></div>
                    @endif
                </div>
            @endforeach
            <div class="absolute inset-0 -z-10 bg-[#0a3768] mix-blend-color" aria-hidden="true"></div>
            <div class="absolute inset-0 -z-10 bg-[linear-gradient(100deg,rgba(4,27,54,.94)_0%,rgba(4,27,54,.7)_48%,rgba(4,27,54,.3)_100%)]" aria-hidden="true"></div>
            <div class="absolute inset-x-0 bottom-0 -z-10 h-1/2 bg-[linear-gradient(to_top,rgba(4,27,54,.92),transparent)]" aria-hidden="true"></div>

            {{-- Garis kontur kedalaman laut --}}
            <svg viewBox="0 0 800 800" class="pointer-events-none absolute -right-48 -top-40 -z-10 h-[820px] w-[820px] text-white opacity-[.13] sm:-right-24" aria-hidden="true" focusable="false">
                <g fill="none" stroke="currentColor" stroke-width="1.2" filter="url(#nv-wobble)">
                    @foreach(range(1, 14) as $ring)
                        <circle cx="400" cy="400" r="{{ 26 * $ring }}" />
                    @endforeach
                </g>
            </svg>

            <div class="mx-auto flex w-[min(1120px,92%)] flex-1 flex-col justify-end pb-12 pt-28 lg:pb-16 lg:pt-36">
                <p class="max-w-[52ch] text-sm text-white/70 sm:text-base">Maritime career, education and opportunities</p>
                <h1 class="mt-4 font-serif text-[clamp(46px,8.6vw,116px)] font-bold leading-[.95] tracking-tight">
                    <span class="block">Advance Your</span>
                    <span class="block">Maritime Career.</span>
                </h1>
                <p class="mt-7 max-w-[56ch] text-base text-[#e8eef5] sm:text-lg">
                    Practical guides, career advice, education opportunities and professional resources for the next generation of maritime professionals.
                </p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                    <a href="{{ $primaryHref }}" class="inline-block rounded-md bg-gold px-6 py-3.5 text-center font-extrabold text-ink transition hover:brightness-95 {{ $focus }}">Explore topics</a>
                    @if($premium->isNotEmpty())
                        <a href="#premium" class="inline-block rounded-md border border-white/55 px-6 py-3.5 text-center font-extrabold text-white transition hover:bg-white/10 {{ $focus }}">Premium files</a>
                    @elseif($lead)
                        <a href="#journal" class="inline-block rounded-md border border-white/55 px-6 py-3.5 text-center font-extrabold text-white transition hover:bg-white/10 {{ $focus }}">Read the journal</a>
                    @endif
                </div>
            </div>

            @if(count($heroItems) > 0)
                {{-- Penggaris kedalaman: tiap penanda = satu berita unggulan --}}
                @if(count($heroItems) > 1)
                    <div class="absolute bottom-48 right-5 top-28 hidden w-8 lg:block xl:right-10">
                        <div class="absolute inset-y-0 left-1/2 w-px bg-white/30"></div>
                        <div class="absolute inset-y-0 left-1/2 w-2.5 bg-[repeating-linear-gradient(to_bottom,rgba(255,255,255,.4)_0,rgba(255,255,255,.4)_1px,transparent_1px,transparent_12px)]"></div>
                        <ul class="relative flex h-full flex-col justify-between py-1">
                            @foreach($heroItems as $k => $item)
                                <li class="relative flex justify-center">
                                    <button type="button" @click="go({{ $k }})" :aria-current="i === {{ $k }} ? 'true' : 'false'"
                                        aria-label="Berita {{ $k + 1 }}: {{ $item['title'] }}"
                                        class="grid size-6 place-items-center {{ $focus }}">
                                        <span class="block size-2.5 rotate-45 border transition"
                                            :class="i === {{ $k }} ? 'scale-150 border-[#f1c84a] bg-[#f1c84a]' : 'border-white/80 bg-[#041b36]'"></span>
                                    </button>
                                    <span x-show="i === {{ $k }}" x-cloak x-transition.opacity
                                        class="pointer-events-none absolute right-8 top-1/2 -translate-y-1/2 whitespace-nowrap rounded bg-white/10 px-2.5 py-1 text-sm text-white backdrop-blur">{{ $item['category'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- Berita yang sedang tampil --}}
                <div class="relative border-t border-white/20 bg-[#041b36]/60 backdrop-blur-md" :aria-live="paused ? 'polite' : 'off'">
                    <div class="mx-auto flex w-[min(1120px,92%)] items-center gap-4 pb-14 pt-4 lg:pb-[4.5rem]">
                        <span class="hidden shrink-0 text-sm text-white/60 sm:block">Sedang diunggulkan</span>
                        <a href="{{ $heroItems[0]['url'] }}" :href="items[i].url" wire:navigate class="group min-w-0 flex-1 {{ $focus }}">
                            <span class="block truncate text-sm font-semibold text-[#f1c84a]" x-text="items[i].category">{{ $heroItems[0]['category'] }}</span>
                            <span class="line-clamp-2 block font-serif text-base font-bold leading-snug group-hover:underline sm:line-clamp-1 sm:text-lg" x-text="items[i].title">{{ $heroItems[0]['title'] }}</span>
                        </a>
                        @if(count($heroItems) > 1)
                            <div class="flex shrink-0 items-center gap-1.5 lg:hidden" aria-hidden="true">
                                @foreach($heroItems as $k => $item)
                                    <span class="h-1 rounded-full transition-all" :class="i === {{ $k }} ? 'w-6 bg-[#f1c84a]' : 'w-2 bg-white/40'"></span>
                                @endforeach
                            </div>
                            <div class="flex shrink-0 gap-2">
                                <button type="button" @click="prev()" aria-label="Berita sebelumnya" class="grid size-10 place-items-center rounded-md border border-white/30 transition hover:bg-white/10 {{ $focus }}">
                                    <svg viewBox="0 0 20 20" class="size-4" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12.5 4 6.5 10l6 6" /></svg>
                                </button>
                                <button type="button" @click="next()" aria-label="Berita berikutnya" class="grid size-10 place-items-center rounded-md border border-white/30 transition hover:bg-white/10 {{ $focus }}">
                                    <svg viewBox="0 0 20 20" class="size-4" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m7.5 4 6 6-6 6" /></svg>
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            @endif
        </section>

        {{-- ===== KATEGORI UNGGULAN ===== --}}
        @if($categories->isNotEmpty())
            <section id="categories" class="relative z-10 -mt-8 scroll-mt-24 rounded-t-[32px] bg-mist pb-16 pt-16 sm:pb-24 sm:pt-20 lg:-mt-12 lg:rounded-t-[48px]">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <div class="grid gap-6 lg:grid-cols-12 lg:items-end">
                        <h2 class="font-serif text-[clamp(30px,4.6vw,56px)] font-bold leading-[1.06] tracking-tight [text-wrap:balance] lg:col-span-8">
                            <span class="mb-3 block font-sans text-lg font-semibold tracking-normal text-ocean sm:text-xl">Start your journey</span>
                            Everything you need to move forward.
                        </h2>
                        <p class="max-w-[46ch] text-muted lg:col-span-4">From your first step as a cadet to your next professional opportunity, Nautivance brings practical maritime information into one place.</p>
                    </div>

                    <div class="mt-12 grid border-b border-[#c9d6e3] lg:grid-cols-2 lg:gap-x-16">
                        @foreach($categories as $category)
                            <a href="{{ route('category.show', $category->slug) }}" wire:navigate wire:key="cat-{{ $category->id }}"
                                class="group relative isolate flex items-center gap-4 border-t border-[#c9d6e3] py-6 before:absolute before:-inset-x-4 before:inset-y-0 before:-z-10 before:origin-left before:scale-x-0 before:rounded-xl before:bg-navy before:transition-transform before:duration-500 hover:before:scale-x-100 focus-visible:before:scale-x-100 sm:gap-5 sm:py-8 {{ $focus }}">
                                <span class="h-4 w-7 shrink-0 bg-gold transition-all duration-500 [clip-path:polygon(0_0,100%_0,78%_50%,100%_100%,0_100%)] group-hover:w-10" aria-hidden="true"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block font-serif text-2xl font-bold leading-tight text-ink transition-colors duration-300 group-hover:text-white group-focus-visible:text-white sm:text-3xl">{{ $category->name }}</span>
                                    <span class="mt-1 line-clamp-2 block text-sm text-muted transition-colors duration-300 group-hover:text-white/75 group-focus-visible:text-white/75">{{ $category->description }}</span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span class="block font-serif text-3xl font-bold tabular-nums leading-none text-navy transition-colors duration-300 group-hover:text-[#f1c84a] group-focus-visible:text-[#f1c84a] sm:text-4xl">{{ $category->published_count }}</span>
                                    <span class="text-xs text-muted transition-colors duration-300 group-hover:text-white/75 group-focus-visible:text-white/75">artikel</span>
                                </span>
                            </a>
                        @endforeach
                    </div>

                    @if($categoriesPage)
                        <div class="mt-8">
                            <a href="{{ $categoriesPage }}" wire:navigate class="inline-block font-extrabold text-navy underline decoration-gold decoration-2 underline-offset-[6px] transition hover:text-ocean {{ $focus }}">Lihat semua kategori</a>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- ===== BERITA UNGGULAN: catatan harian redaksi ===== --}}
        @if($lead)
            <section id="journal" class="scroll-mt-24 bg-white py-16 sm:py-24">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <h2 class="font-serif text-[clamp(30px,4.6vw,56px)] font-bold leading-[1.06] tracking-tight [text-wrap:balance]">Practical maritime guides.</h2>

                    <div class="mt-12 grid gap-12 lg:grid-cols-12 lg:gap-14">
                        {{-- Berita utama --}}
                        <a href="{{ $articleUrl($lead) }}" wire:navigate wire:key="lead-{{ $lead->id }}"
                            class="group block {{ $log->isNotEmpty() ? 'lg:col-span-7' : 'lg:col-span-12' }} {{ $focus }}">
                            <div class="relative aspect-[16/11] overflow-hidden rounded-xl bg-[linear-gradient(135deg,#0a3768,#0e78b8)]">
                                @if($img = $thumb($lead->thumbnail))
                                    <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="h-full w-full object-cover transition duration-700 group-hover:scale-105">
                                @else
                                    <span class="absolute bottom-2 left-6 font-serif text-[9rem] font-bold leading-none text-white/15" aria-hidden="true">{{ Str::upper(Str::substr($lead->category?->name ?? 'N', 0, 1)) }}</span>
                                @endif
                            </div>
                            <div class="mt-6 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                                <span class="font-bold text-[#8a6a0f]">{{ $lead->category?->name }}</span>
                                @if($s = $stamp($lead))
                                    <time datetime="{{ $lead->published_at->toDateString() }}" class="text-sm text-muted">{{ $s['day'] }} {{ $s['mon'] }} {{ $s['year'] }}</time>
                                @endif
                            </div>
                            <h3 class="mt-2 max-w-[24ch] font-serif text-3xl font-bold leading-[1.1] tracking-tight group-hover:text-ocean sm:text-4xl lg:text-[44px]">{{ $lead->title }}</h3>
                            <p class="mt-4 line-clamp-3 max-w-[60ch] text-muted">{{ $lead->excerpt }}</p>
                            <span class="mt-5 inline-block font-extrabold text-navy underline decoration-gold decoration-2 underline-offset-[6px]">Baca selengkapnya</span>
                        </a>

                        {{-- Berita unggulan lain, bergaya catatan harian dengan stempel tanggal --}}
                        @if($log->isNotEmpty())
                            <ol class="lg:col-span-5">
                                @foreach($log as $article)
                                    <li wire:key="log-{{ $article->id }}" class="border-t border-slate-200 last:border-b">
                                        <a href="{{ $articleUrl($article) }}" wire:navigate class="group grid grid-cols-[3.5rem_1fr] gap-5 py-6 {{ $focus }}">
                                            @if($s = $stamp($article))
                                                <time datetime="{{ $article->published_at->toDateString() }}" class="text-center leading-none">
                                                    <span class="block font-serif text-4xl font-bold tabular-nums text-navy">{{ $s['day'] }}</span>
                                                    <span class="mt-1 block text-sm text-muted">{{ $s['mon'] }}</span>
                                                </time>
                                            @else
                                                <span aria-hidden="true"></span>
                                            @endif
                                            <span class="min-w-0">
                                                <span class="block text-sm font-bold text-[#8a6a0f]">{{ $article->category?->name }}</span>
                                                <span class="mt-1 line-clamp-2 block font-serif text-xl font-bold leading-snug group-hover:text-ocean group-hover:underline group-hover:decoration-gold group-hover:decoration-2 group-hover:underline-offset-4">{{ $article->title }}</span>
                                            </span>
                                        </a>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                </div>
            </section>
        @endif

        {{-- ===== LATEST NEWS: arus berita terbaru ===== --}}
        @if($latest->isNotEmpty())
        <section id="latest" class="scroll-mt-24 bg-mist py-16 sm:py-24">
            <div class="mx-auto w-[min(1120px,92%)]">
                <div class="grid gap-6 lg:grid-cols-12 lg:items-end">
                    <h2 class="font-serif text-[clamp(30px,4.6vw,56px)] font-bold leading-[1.06] tracking-tight [text-wrap:balance] lg:col-span-8">
                        <span class="mb-3 block font-sans text-lg font-semibold tracking-normal text-ocean sm:text-xl">Latest news</span>
                        Fresh from the deck.
                    </h2>
                    <p class="max-w-[46ch] text-muted lg:col-span-4">Berita dan panduan terbaru yang baru saja diterbitkan redaksi Nautivance.</p>
                </div>

                <div class="mt-12 grid gap-8 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach($latest as $article)
                        <a href="{{ $articleUrl($article) }}" wire:navigate wire:key="latest-{{ $article->id }}"
                            class="group flex flex-col {{ $focus }}">
                            <div class="relative aspect-[16/10] overflow-hidden rounded-xl bg-[linear-gradient(135deg,#0a3768,#0e78b8)]">
                                @if($img = $thumb($article->thumbnail))
                                    <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                        class="h-full w-full object-cover transition duration-700 group-hover:scale-105">
                                @else
                                    <span class="absolute bottom-2 left-5 font-serif text-[6rem] font-bold leading-none text-white/15" aria-hidden="true">{{ Str::upper(Str::substr($article->category?->name ?? 'N', 0, 1)) }}</span>
                                @endif
                                @if($s = $stamp($article))
                                    <time datetime="{{ $article->published_at->toDateString() }}"
                                        class="absolute left-3 top-3 grid size-14 place-items-center rounded-md bg-white/95 text-center leading-none shadow-sm">
                                        <span class="block font-serif text-xl font-bold tabular-nums text-navy">{{ $s['day'] }}</span>
                                        <span class="mt-0.5 block text-[10px] font-semibold uppercase tracking-wide text-muted">{{ $s['mon'] }}</span>
                                    </time>
                                @endif
                            </div>
                            <span class="mt-5 block text-sm font-bold text-[#8a6a0f]">{{ $article->category?->name }}</span>
                            <h3 class="mt-1.5 line-clamp-2 font-serif text-xl font-bold leading-snug transition-colors group-hover:text-ocean sm:text-2xl">{{ $article->title }}</h3>
                            <p class="mt-2 line-clamp-2 text-sm text-muted">{{ $article->excerpt }}</p>
                            <span class="mt-4 inline-block text-sm font-extrabold text-navy underline decoration-gold decoration-2 underline-offset-[6px]">Baca selengkapnya</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
        @endif

        {{-- ===== FILE PREMIUM: daftar muatan ===== --}}
        @if($premium->isNotEmpty())
            <section id="premium" class="relative isolate scroll-mt-24 overflow-hidden bg-[#06254a] py-16 text-white sm:py-24">
                <svg viewBox="0 0 800 800" class="pointer-events-none absolute -left-60 -top-32 -z-10 h-[760px] w-[760px] text-white opacity-[.1]" aria-hidden="true" focusable="false">
                    <g fill="none" stroke="currentColor" stroke-width="1.2" filter="url(#nv-wobble)">
                        @foreach(range(1, 12) as $ring)
                            <circle cx="400" cy="400" r="{{ 30 * $ring }}" />
                        @endforeach
                    </g>
                </svg>

                <div class="mx-auto grid w-[min(1120px,92%)] gap-14 lg:grid-cols-12 lg:items-center">
                    <div class="lg:col-span-5">
                        <h2 class="max-w-[14ch] font-serif text-[clamp(30px,4.6vw,56px)] font-bold leading-[1.06] tracking-tight [text-wrap:balance]">Dokumen lengkap untuk dibawa berlayar.</h2>
                        <p class="mt-5 max-w-[44ch] text-white/75">Baca pratinjau gratis dulu. Kalau cocok, bayar sekali untuk membuka file lengkapnya. Tanpa langganan dan tanpa akun.</p>

                        {{-- Tumpukan dokumen: halaman depan terbuka, sisanya terkunci --}}
                        <div class="relative mt-12 h-[17rem] w-[13rem] sm:h-[19rem] sm:w-[14.5rem]" aria-hidden="true">
                            <div class="absolute inset-0 -rotate-[9deg] rounded-md bg-white/10"></div>
                            <div class="absolute inset-0 rotate-[5deg] rounded-md bg-white/25"></div>
                            <div class="nv-float absolute inset-0 overflow-hidden rounded-md bg-white shadow-[0_30px_60px_rgba(0,0,0,.45)]" style="--r:-2deg">
                                <div class="flex h-11 items-center justify-between bg-[#0a3768] px-4">
                                    <span class="h-2 w-16 rounded-full bg-white/70"></span>
                                    <span class="rounded-sm bg-gold px-1.5 py-0.5 text-[10px] font-extrabold text-ink">PDF</span>
                                </div>
                                <div class="space-y-2.5 px-4 pt-5">
                                    <span class="block h-3 w-4/5 rounded-full bg-slate-800/80"></span>
                                    <span class="block h-2 w-full rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-11/12 rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-full rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-3/4 rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-full rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-5/6 rounded-full bg-slate-300"></span>
                                    <span class="block h-2 w-full rounded-full bg-slate-300"></span>
                                </div>
                                <div class="absolute inset-x-0 bottom-0 grid h-[48%] place-items-center bg-[linear-gradient(to_bottom,transparent,#06254a_72%)]">
                                    <svg viewBox="0 0 24 24" class="mt-6 size-9 text-[#f1c84a]" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="9" rx="2" /><path d="M8 11V8a4 4 0 0 1 8 0v3" /></svg>
                                </div>
                            </div>
                        </div>
                    </div>

                    <ul class="lg:col-span-7">
                        @foreach($premium as $file)
                            <li wire:key="prem-{{ $file->id }}" class="border-t border-white/20 last:border-b">
                                <a href="{{ $articleUrl($file) }}" wire:navigate class="group block py-6 sm:py-7 {{ $focus }}">
                                    <span class="flex items-end gap-3 sm:gap-4">
                                        <span class="font-serif text-xl font-bold leading-snug transition-colors group-hover:text-[#f1c84a] sm:text-2xl">{{ $file->title }}</span>
                                        <span class="mb-2 min-w-6 flex-1 border-b-2 border-dotted border-white/35" aria-hidden="true"></span>
                                        <span class="shrink-0 font-serif text-xl font-bold tabular-nums text-[#f1c84a] sm:text-2xl">{{ \App\Models\ArticleProduct::rupiah($file->price) }}</span>
                                    </span>
                                    <span class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-white/65">
                                        <span>{{ $file->category?->name }}</span>
                                        <span class="inline-flex items-center gap-1.5">
                                            <svg viewBox="0 0 24 24" class="size-4 text-[#f1c84a]" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z" /><circle cx="12" cy="12" r="3" /></svg>
                                            Pratinjau gratis hlm. {{ $file->preview_range }}
                                        </span>
                                    </span>
                                    @if(filled($file->excerpt))
                                        <span class="mt-3 line-clamp-2 block max-w-[62ch] text-white/75">{{ $file->excerpt }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif
    </main>
</div>