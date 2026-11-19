<?php

use App\Models\Article;
use App\Models\Category;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    // Hanya artikel TERBIT yang tampil, walau penanda unggulannya masih ada.
    // Kolom `content` tidak diambil. Tanpa cache, jadi perubahan admin langsung terlihat.
    #[Computed]
    public function articles()
    {
        return Article::query()
            ->with('category:id,name,slug')
            ->where('status', 'published')->where('is_featured', true)
            ->select('id', 'category_id', 'title', 'slug', 'excerpt', 'thumbnail', 'published_at')
            ->orderBy('featured_order')->orderBy('id')
            ->get();
    }

    #[Computed]
    public function categories()
    {
        return Category::query()
            ->where('is_featured', true)
            ->select('id', 'name', 'slug', 'description')
            ->orderBy('featured_order')->orderBy('id')
            ->get();
    }
};
?>

@php
    // URL gambar yang aman: http(s) atau path lokal. Skema lain (javascript:, data:) ditolak.
    // Berupa closure di view (bukan method publik) supaya tidak bisa dipanggil dari browser.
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
@endphp

<div>
    @if($this->articles->isNotEmpty() || $this->categories->isNotEmpty())
        <section class="py-16 md:py-20">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">

                {{-- ===== KATEGORI UNGGULAN ===== --}}
                @if($this->categories->isNotEmpty())
                    <div class="mb-12">
                        <div class="mb-5 text-xs font-extrabold uppercase tracking-[0.18em] text-amber-500">Jelajahi topik</div>
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                            @foreach($this->categories as $category)
                                <a href="{{ route('category.show', $category->slug) }}" wire:navigate wire:key="fcat-{{ $category->id }}"
                                    class="rounded-2xl border border-slate-200 bg-white p-4 transition hover:-translate-y-1 hover:border-[#d7a72b] hover:shadow-lg">
                                    <h3 class="font-serif font-bold text-[#10243a]">{{ $category->name }}</h3>
                                    <p class="mt-1 line-clamp-2 text-xs text-slate-500">{{ $category->description }}</p>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- ===== ARTIKEL UNGGULAN ===== --}}
                @if($this->articles->isNotEmpty())
                    <div class="mb-8 max-w-2xl">
                        <div class="text-xs font-extrabold uppercase tracking-[0.18em] text-amber-500">Unggulan</div>
                        <h2 class="mt-2 font-serif text-3xl font-bold text-[#10243a] md:text-4xl">Pilihan editor</h2>
                    </div>

                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach($this->articles as $article)
                            @php($img = $thumb($article->thumbnail))
                            <a href="{{ Route::has('article.show') ? route('article.show', $article->slug) : '#' }}" wire:navigate wire:key="fart-{{ $article->id }}"
                                class="block overflow-hidden rounded-2xl border border-slate-200 bg-white transition hover:-translate-y-1 hover:shadow-lg">
                                @if($img)
                                    <img src="{{ $img }}" alt="" loading="lazy" referrerpolicy="no-referrer" class="aspect-[3/2] w-full object-cover">
                                @else
                                    <div class="aspect-[3/2] w-full bg-gradient-to-br from-[#0a3768] to-[#1474bd]"></div>
                                @endif
                                <div class="p-5">
                                    <small class="text-xs font-extrabold uppercase tracking-wide text-amber-500">{{ $article->category?->name }}</small>
                                    <h3 class="mt-1 line-clamp-2 font-serif text-lg font-bold text-[#10243a]">{{ $article->title }}</h3>
                                    <p class="mt-2 line-clamp-3 text-sm text-slate-500">{{ $article->excerpt }}</p>
                                </div>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    @endif
</div>