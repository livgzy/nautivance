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
@endphp

<div class="bg-mist leading-[1.6] text-ink">
    <main>
        {{-- ===== HERO ===== --}}
        <section class="flex min-h-[520px] items-center bg-cover bg-center text-white bg-[linear-gradient(115deg,rgba(4,27,54,.95),rgba(7,57,101,.86)),url('/images/nautivance-logo.png')] md:min-h-[560px] lg:min-h-[600px]">
            <div class="mx-auto w-[min(1120px,92%)] py-14 md:py-[75px]">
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
            </div>
        </section>

        {{-- ===== KATEGORI (dari database) ===== --}}
        @if($this->categories->isNotEmpty())
            <section id="categories" class="scroll-mt-24 py-14 sm:py-[72px]">
                <div class="mx-auto w-[min(1120px,92%)]">
                    <div class="mb-6 max-w-[680px] sm:mb-[30px]">
                        <div class="text-[11px] font-extrabold uppercase tracking-[.14em] text-[#f1c84a] sm:text-xs sm:tracking-[.18em]">Start your journey</div>
                        <h2 class="my-2 font-serif text-[28px] font-bold leading-[1.15] sm:text-[32px] lg:text-[38px]">Everything you need to move forward.</h2>
                        <p class="text-muted">From your first step as a cadet to your next professional opportunity, Nautivance brings practical maritime information into one place.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 sm:gap-[18px] lg:grid-cols-3">
                        @foreach($this->categories as $category)
                            <a href="{{ route('category.show', $category->slug) }}" wire:navigate wire:key="cat-{{ $category->id }}"
                                class="block scroll-mt-24 transition duration-300 ease-out hover:-translate-y-2">
                                <div class="h-full rounded-[14px] border border-slate-200 bg-white p-5 shadow-[0_8px_25px_rgba(11,35,60,.05)] transition-shadow duration-300 hover:shadow-[0_16px_35px_rgba(11,35,60,.12)] sm:p-[26px]">
                                    <div class="grid size-12 place-items-center rounded-xl bg-gradient-to-br from-navy to-ocean font-serif text-xl font-bold text-white">
                                        {{ Str::upper(Str::substr($category->name, 0, 1)) }}
                                    </div>
                                    <h3 class="mb-[7px] mt-3 text-lg font-bold sm:text-xl">{{ $category->name }}</h3>
                                    <p class="line-clamp-3 text-sm text-muted">{{ $category->description }}</p>
                                    <p class="mt-4 text-xs font-extrabold uppercase tracking-wide text-gold">{{ $category->published_count }} artikel</p>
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
            <section id="journal" class="scroll-mt-24 bg-navy py-14 text-white sm:py-[72px]">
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
        <section id="newsletter" class="scroll-mt-24 bg-[#edf3f8] py-14 sm:py-[72px]">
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