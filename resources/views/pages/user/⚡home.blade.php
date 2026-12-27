<?php

use App\Models\Article;
use App\Models\Category;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Nautivance — Advance Your Maritime Career')] class extends Component {
    public string $email = '';

    public bool $subscribed = false;

    // Kategori: yang diunggulkan admin tampil dulu (sesuai urutan), sisanya urut nama, maksimal 6.
    #[Computed]
    public function categories()
    {
        return Category::query()
            ->withCount(['articles as published_count' => fn ($q) => $q->where('status', 'published')])
            ->orderByDesc('is_featured')
            ->orderBy('featured_order')
            ->orderBy('name')
            ->limit(6)
            ->get(['id', 'name', 'slug', 'description', 'is_featured', 'featured_order']);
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

    // Artikel terbaru di luar yang sudah tampil di bagian unggulan.
    #[Computed]
    public function latest()
    {
        return Article::query()
            ->with('category:id,name,slug')
            ->where('status', 'published')
            ->whereNotIn('id', $this->featured->pluck('id'))
            ->select('id', 'category_id', 'title', 'slug', 'excerpt', 'thumbnail', 'published_at')
            ->latest('published_at')
            ->limit(6)
            ->get();
    }

    // Tampilan subscribe sudah ada, tetapi BELUM menyimpan apa pun.
    // TODO: saat fitur diaktifkan, simpan ke tabel newsletter_subscribers (validasi, rate limit, honeypot).
    public function subscribe(): void
    {
        $this->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
        ]);

        $this->reset('email');
        $this->subscribed = true;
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
    $hero = $this->featured->first();
    $rest = $this->featured->slice(1);
    $heroItems = $this->featured->map(fn ($article) => [
        'id' => $article->id,
        'title' => $article->title,
        'category' => $article->category?->name ?? 'Maritime',
        'url' => $articleUrl($article),
        'thumbnail' => $thumb($article->thumbnail),
    ])->values()->all();
@endphp

<div class="home-page bg-mist leading-[1.6] text-ink">
    <main>
        {{-- ===== HERO ===== --}}
        <section class="home-hero relative flex min-h-[520px] items-center overflow-hidden bg-cover bg-center text-white bg-[linear-gradient(115deg,rgba(4,27,54,.95),rgba(7,57,101,.86))] md:min-h-[560px] lg:min-h-[600px]">
            <div class="mx-auto grid w-[min(1120px,92%)] gap-10 py-14 md:py-[75px] lg:grid-cols-[minmax(0,1fr)_minmax(280px,360px)] lg:items-center">
                <div class="max-w-[680px]">
                    <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">
                        Maritime Career • Education • Opportunities
                    </div>
                    <h1 class="my-4 font-serif text-[length:clamp(34px,7vw,70px)] font-bold leading-[1.05]">
                        Advance Your Maritime Career.
                    </h1>
                    <p class="max-w-[620px] text-base text-[#e8eef5] sm:text-[19px]">
                        Practical guides, career advice, education opportunities and professional resources for the next generation of maritime professionals.
                    </p>
                    <div class="mt-7 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        <a href="#categories" class="inline-block rounded-lg bg-gold px-5 py-[13px] text-center font-extrabold text-ink transition hover:brightness-95">
                            Explore Topics →
                        </a>
                        <a href="#journal" class="inline-block rounded-lg border border-white/55 px-5 py-[13px] text-center font-extrabold text-white transition hover:bg-white/10">
                            Read the Journal
                        </a>
                    </div>
                </div>

                @if($hero)
                    <a
                        href="{{ $articleUrl($hero) }}"
                        wire:navigate
                        x-data="{ activeHero: 0, heroes: @js($heroItems) }"
                        x-init="if (heroes.length > 1) setInterval(() => activeHero = (activeHero + 1) % heroes.length, 5000)"
                        class="home-hero-story group relative block overflow-hidden rounded-[22px] border border-white/20 bg-white/10 p-3 shadow-[0_24px_70px_rgba(0,0,0,.24)] backdrop-blur-sm transition duration-300 hover:-translate-y-2 hover:border-gold/60"
                        :href="heroes[activeHero].url"
                    >
                        <div class="relative aspect-[4/3] overflow-hidden rounded-[15px]">
                            <template x-if="heroes[activeHero].thumbnail">
                                <img :src="heroes[activeHero].thumbnail" alt="" loading="lazy" referrerpolicy="no-referrer" class="h-full w-full object-cover opacity-90 transition duration-500 group-hover:scale-105">
                            </template>
                            <template x-if="!heroes[activeHero].thumbnail">
                                <div class="flex h-full w-full items-end bg-[linear-gradient(135deg,#0a3768,#1474bd)] p-4 font-serif text-lg font-bold text-white" x-text="heroes[activeHero].title"></div>
                            </template>
                            <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-[#06254a]/35 to-transparent"></div>
                        </div>
                        <div class="px-2 pb-2 pt-4">
                            <p class="text-[10px] font-extrabold uppercase tracking-[.2em] text-[#f1c84a]">Editor's pick</p>
                            <h2 class="mt-2 line-clamp-3 font-serif text-xl font-bold leading-tight text-white"><span x-text="heroes[activeHero].title">{{ $hero->title }}</span></h2>
                            <span class="mt-4 inline-flex items-center gap-2 text-sm font-bold text-white/75 transition group-hover:text-white">Read the story <span aria-hidden="true">↗</span></span>
                        </div>
                    </a>
                @else
                    <div class="home-hero-compass relative hidden aspect-square items-center justify-center rounded-full border border-white/20 bg-white/5 lg:flex">
                        <div class="absolute inset-7 rounded-full border border-gold/40"></div>
                        <div class="absolute inset-14 rounded-full border border-white/15"></div>
                        <span class="font-serif text-7xl font-bold text-gold/80">N</span>
                    </div>
                @endif
            </div>
        </section>

        <div class="home-stats-strip relative z-10 mx-auto -mt-8 grid w-[min(1120px,92%)] grid-cols-3 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_18px_45px_rgba(6,37,74,.1)]">
            <div class="border-r border-slate-100 px-3 py-4 text-center sm:px-6 sm:py-5">
                <strong class="block font-serif text-xl text-navy sm:text-2xl">{{ $this->categories->count() }}</strong>
                <span class="text-[9px] font-extrabold uppercase tracking-[.12em] text-muted sm:text-[11px] sm:tracking-[.16em]">Topik terkurasi</span>
            </div>
            <div class="border-r border-slate-100 px-3 py-4 text-center sm:px-6 sm:py-5">
                <strong class="block font-serif text-xl text-navy sm:text-2xl">{{ $this->featured->count() }}</strong>
                <span class="text-[9px] font-extrabold uppercase tracking-[.12em] text-muted sm:text-[11px] sm:tracking-[.16em]">Pilihan editor</span>
            </div>
            <div class="px-3 py-4 text-center sm:px-6 sm:py-5">
                <strong class="block font-serif text-xl text-navy sm:text-2xl">{{ $this->latest->count() }}</strong>
                <span class="text-[9px] font-extrabold uppercase tracking-[.12em] text-muted sm:text-[11px] sm:tracking-[.16em]">Artikel terbaru</span>
            </div>
        </div>

        {{-- ===== KATEGORI (dari database) ===== --}}
        @if($this->categories->isNotEmpty())
            <section id="categories" class="home-topics-section scroll-mt-24 py-14 sm:py-[72px]">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <div class="home-topics-heading mb-6 max-w-[680px] sm:mb-[30px]">
                        <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">Start your journey</div>
                        <h2 class="my-2 font-serif text-[28px] font-bold leading-[1.15] sm:text-[32px] lg:text-[38px]">Everything you need to move forward.</h2>
                        <p class="text-muted">From your first step as a cadet to your next professional opportunity, Nautivance brings practical maritime information into one place.</p>
                    </div>

                    <div class="home-topic-grid grid gap-4 sm:grid-cols-2 sm:gap-[18px] lg:grid-cols-3">
                        @foreach($this->categories as $category)
                            <a href="{{ route('category.show', $category->slug) }}" wire:navigate wire:key="cat-{{ $category->id }}"
                                class="home-topic-link group block scroll-mt-24 transition duration-300 ease-out hover:-translate-y-2">
                                <div class="home-category-card home-topic-card h-full rounded-[14px] border border-slate-200 bg-white p-5 shadow-[0_8px_25px_rgba(11,35,60,.05)] transition-shadow duration-300 hover:shadow-[0_16px_35px_rgba(11,35,60,.12)] sm:p-[26px]">
                                    <div class="flex items-start justify-between gap-4">
                                        <div class="home-topic-icon grid size-12 place-items-center rounded-xl bg-gradient-to-br from-navy to-ocean font-serif text-xl font-bold text-white">
                                            {{ Str::upper(Str::substr($category->name, 0, 1)) }}
                                        </div>
                                        <span class="home-topic-number font-mono text-xs font-bold tracking-widest text-slate-300">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                    </div>
                                    <h3 class="mb-[7px] mt-5 text-lg font-bold sm:text-xl">{{ $category->name }}</h3>
                                    <p class="line-clamp-3 text-sm leading-relaxed text-muted">{{ $category->description }}</p>
                                    <div class="home-topic-footer mt-5 flex items-center justify-between gap-3">
                                        <p class="text-xs font-extrabold uppercase tracking-wide text-gold">{{ $category->published_count }} artikel</p>
                                        <span class="home-topic-arrow grid size-8 place-items-center rounded-full border border-slate-200 text-lg text-ocean">↗</span>
                                    </div>
                                </div>
                            </a>
                        @endforeach
                    </div>

                    <div class="mt-8 text-center">
                        <a href="{{ '#' }}" wire:navigate class="inline-block rounded-lg border border-slate-300 bg-white px-5 py-[13px] font-extrabold text-ink transition hover:border-gold">
                            Lihat semua kategori →
                        </a>
                    </div>
                </div>
            </section>
        @endif

        {{-- ===== ARTIKEL UNGGULAN (dari database) ===== --}}
        @if($hero)
            <section id="journal" class="home-journal scroll-mt-24 bg-navy py-14 text-white sm:py-[72px]">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <div class="mb-6 max-w-[680px] sm:mb-[30px]">
                        <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">Editor's picks</div>
                        <h2 class="my-2 font-serif text-[28px] font-bold leading-[1.15] sm:text-[32px] lg:text-[38px]">Practical maritime guides.</h2>
                    </div>

                    {{-- Sorotan utama: artikel unggulan urutan pertama --}}
                    <a href="{{ $articleUrl($hero) }}" wire:navigate wire:key="hero-{{ $hero->id }}"
                        class="group mb-5 grid overflow-hidden rounded-[14px] bg-white text-ink transition hover:shadow-[0_16px_35px_rgba(0,0,0,.25)] lg:grid-cols-2">
                        @if($img = $thumb($hero->thumbnail))
                            <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="aspect-[3/2] h-full w-full object-cover lg:aspect-auto">
                        @else
                            <div class="aspect-[3/2] w-full bg-[linear-gradient(135deg,#0a3768,#0e78b8)] lg:aspect-auto"></div>
                        @endif
                        <div class="flex flex-col justify-center p-6 sm:p-8">
                            <small class="text-[13px] font-extrabold uppercase tracking-[.1em] text-gold">{{ $hero->category?->name }}</small>
                            <h3 class="mt-2 font-serif text-2xl font-bold leading-tight group-hover:text-ocean sm:text-3xl">{{ $hero->title }}</h3>
                            <p class="mt-3 line-clamp-3 text-muted">{{ $hero->excerpt }}</p>
                            <span class="mt-5 text-sm font-extrabold text-ocean">Baca selengkapnya →</span>
                        </div>
                    </a>

                    @if($rest->isNotEmpty())
                        <div class="grid gap-4 sm:grid-cols-2 sm:gap-[18px] lg:grid-cols-3">
                            @foreach($rest as $article)
                                <a href="{{ $articleUrl($article) }}" wire:navigate wire:key="feat-{{ $article->id }}"
                                    class="block overflow-hidden rounded-[14px] bg-white text-ink transition duration-300 hover:-translate-y-1 hover:shadow-[0_16px_35px_rgba(0,0,0,.25)]">
                                    @if($img = $thumb($article->thumbnail))
                                        <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="aspect-[3/2] w-full object-cover">
                                    @else
                                        <div class="aspect-[3/2] w-full bg-[linear-gradient(135deg,#0a3768,#0e78b8)]"></div>
                                    @endif
                                    <div class="p-5">
                                        <small class="text-[13px] font-extrabold uppercase tracking-[.1em] text-gold">{{ $article->category?->name }}</small>
                                        <h3 class="mt-1 line-clamp-2 font-serif text-lg font-bold">{{ $article->title }}</h3>
                                        <p class="mt-2 line-clamp-3 text-sm text-muted">{{ $article->excerpt }}</p>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- ===== ARTIKEL TERBARU (dari database) ===== --}}
        @if($this->latest->isNotEmpty())
            <section class="py-14 sm:py-[72px]">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <div class="mb-6 max-w-[680px] sm:mb-[30px]">
                        <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">From the journal</div>
                        <h2 class="my-2 font-serif text-[28px] font-bold leading-[1.15] sm:text-[32px] lg:text-[38px]">Latest articles.</h2>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 sm:gap-[18px] lg:grid-cols-3">
                        @foreach($this->latest as $article)
                            <a href="{{ $articleUrl($article) }}" wire:navigate wire:key="late-{{ $article->id }}"
                                class="block overflow-hidden rounded-[14px] border border-slate-200 bg-white transition duration-300 hover:-translate-y-1 hover:shadow-[0_16px_35px_rgba(11,35,60,.12)]">
                                @if($img = $thumb($article->thumbnail))
                                    <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="aspect-[3/2] w-full object-cover">
                                @else
                                    <div class="flex h-[110px] items-end bg-[linear-gradient(135deg,#0a3768,#0e78b8)] p-[18px] font-extrabold text-white sm:h-[130px]">{{ Str::limit($article->title, 50) }}</div>
                                @endif
                                <div class="p-5">
                                    <small class="text-[13px] font-extrabold uppercase tracking-[.1em] text-gold">{{ $article->category?->name }}</small>
                                    <h3 class="mt-1 line-clamp-2 font-serif text-lg font-bold">{{ $article->title }}</h3>
                                    <p class="mt-2 line-clamp-3 text-sm text-muted">{{ $article->excerpt }}</p>
                                    <p class="mt-3 text-xs text-slate-400">{{ $article->published_at?->format('d M Y') }}</p>
                                </div>
                            </a>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif
        {{-- ===== NEWSLETTER (tampilan saja, belum menyimpan ke database) ===== --}}
        <section id="newsletter" class="home-newsletter scroll-mt-24 bg-[#edf3f8] py-14 sm:py-[72px]">
            <div class="mx-auto w-[min(1120px,92%)]">
                <div class="mb-6 max-w-[680px] sm:mb-[30px]">
                    <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">Stay ahead</div>
                    <h2 class="my-2 font-serif text-[28px] font-bold leading-[1.15] sm:text-[32px] lg:text-[38px]">Join the Nautivance community.</h2>
                    <p class="text-muted">Get useful maritime career resources, scholarship opportunities and new guides by email.</p>
                </div>

                <form wire:submit="subscribe" class="flex max-w-[620px] flex-col gap-2.5 sm:flex-row" novalidate>
                    <input
                        type="email"
                        wire:model="email"
                        placeholder="Your email address"
                        aria-label="Email address"
                        autocomplete="email"
                        maxlength="255"
                        class="min-w-0 flex-1 rounded-lg border border-[#cbd6e2] bg-white p-[15px] text-base focus:border-ocean focus:outline-none focus:ring-2 focus:ring-ocean/25"
                    >
                    <button type="submit" wire:loading.attr="disabled" wire:target="subscribe"
                        class="w-full cursor-pointer whitespace-nowrap rounded-lg bg-gold px-5 py-[13px] font-extrabold text-ink transition hover:brightness-95 disabled:opacity-60 sm:w-auto">
                        <span wire:loading.remove wire:target="subscribe">Subscribe</span>
                        <span wire:loading wire:target="subscribe">Mengirim...</span>
                    </button>
                </form>

                @error('email')
                    <p role="alert" class="mt-2.5 text-sm font-semibold text-red-700">{{ $message }}</p>
                @enderror

                @if ($subscribed)
                    <p role="status" class="mt-2.5 text-sm font-semibold text-green-700">Terima kasih! Kamu sudah terdaftar.</p>
                @endif
            </div>
        </section>
    </main>
</div>
