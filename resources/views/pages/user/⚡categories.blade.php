<?php

use App\Models\Category;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Kategori - Nautivance')] class extends Component
{
    // Hanya artikel berstatus published yang dihitung, jadi draft tidak bocor lewat angka.
    // Kategori baru buatan admin otomatis ikut tampil.
    #[Computed]
    public function categories()
    {
        return Category::query()
            ->withCount(['articles as published_count' => fn ($q) => $q->where('status', 'published')])
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'description']);
    }
};
?>

@php
    $categories = $this->categories;
    $totalArticles = (int) $categories->sum('published_count');
    $focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#f1c84a]';
@endphp

<div class="overflow-x-clip bg-mist text-ink">
    {{-- ===== JUDUL ===== --}}
    <section class="relative isolate overflow-hidden pb-10 pt-16 sm:pb-14 sm:pt-24">
        <svg width="0" height="0" class="absolute" aria-hidden="true" focusable="false">
            <defs>
                <filter id="nv-wobble-cat" x="-10%" y="-10%" width="120%" height="120%">
                    <feTurbulence type="fractalNoise" baseFrequency="0.011" numOctaves="2" seed="11" result="noise" />
                    <feDisplacementMap in="SourceGraphic" in2="noise" scale="90" />
                </filter>
            </defs>
        </svg>
        {{-- Garis kontur kedalaman laut, sama seperti di halaman utama tetapi sangat tipis --}}
        <svg viewBox="0 0 800 800" class="pointer-events-none absolute -right-52 -top-56 -z-10 h-[760px] w-[760px] text-navy opacity-[.08] [-webkit-mask-image:linear-gradient(to_bottom,black_45%,transparent_90%)] [mask-image:linear-gradient(to_bottom,black_45%,transparent_90%)]" aria-hidden="true" focusable="false">
            <g fill="none" stroke="currentColor" stroke-width="1.2" filter="url(#nv-wobble-cat)">
                @foreach(range(1, 13) as $ring)
                    <circle cx="400" cy="400" r="{{ 28 * $ring }}" />
                @endforeach
            </g>
        </svg>

        <div class="mx-auto w-[min(1120px,92%)]">
            <h1 class="font-serif text-[clamp(38px,6.4vw,76px)] font-bold leading-[1] tracking-tight">Semua kategori</h1>
            <p class="mt-5 max-w-[52ch] text-base text-muted sm:text-lg">Pilih topik yang kamu butuhkan, mulai dari karier, panduan pelaut, pendidikan, sampai lowongan.</p>
            @if($categories->isNotEmpty())
                <p class="mt-3 text-sm text-muted">{{ number_format($categories->count()) }} kategori, {{ number_format($totalArticles) }} artikel terbit</p>
            @endif
        </div>
    </section>

    {{-- ===== DAFTAR KATEGORI ===== --}}
    <section class="pb-20 sm:pb-28">
        <div class="mx-auto w-[min(1120px,92%)]">
            @if($categories->isNotEmpty())
                <ul class="border-b border-[#c9d6e3]">
                    @foreach($categories as $category)
                        <li wire:key="cat-{{ $category->id }}">
                            <a href="{{ route('category.show', $category->slug) }}" wire:navigate
                                class="group relative isolate flex items-start gap-4 border-t border-[#c9d6e3] py-6 before:absolute before:-inset-x-4 before:inset-y-0 before:-z-10 before:origin-left before:scale-x-0 before:rounded-xl before:bg-navy before:transition-transform before:duration-500 hover:before:scale-x-100 focus-visible:before:scale-x-100 sm:gap-6 sm:py-8 {{ $focus }}">
                                <span class="mt-[7px] h-4 w-7 shrink-0 bg-gold transition-all sm:mt-[14px] duration-500 [clip-path:polygon(0_0,100%_0,78%_50%,100%_100%,0_100%)] group-hover:w-10" aria-hidden="true"></span>

                                <span class="min-w-0 flex-1">
                                    <span class="block font-serif text-2xl font-bold leading-tight text-ink transition-colors duration-300 group-hover:text-white group-focus-visible:text-white sm:text-4xl">{{ $category->name }}</span>
                                    @if(filled($category->description))
                                        <span class="mt-1.5 block max-w-[62ch] text-sm text-muted transition-colors duration-300 group-hover:text-white/75 group-focus-visible:text-white/75 sm:text-base">{{ $category->description }}</span>
                                    @endif
                                </span>

                                <span class="shrink-0 text-right">
                                    @if($category->published_count > 0)
                                        <span class="block font-serif text-3xl font-bold tabular-nums leading-none text-navy transition-colors duration-300 group-hover:text-[#f1c84a] group-focus-visible:text-[#f1c84a] sm:text-5xl">{{ $category->published_count }}</span>
                                        <span class="text-xs text-muted transition-colors duration-300 group-hover:text-white/75 group-focus-visible:text-white/75 sm:text-sm">artikel</span>
                                    @else
                                        <span class="mt-1 block text-sm text-muted transition-colors duration-300 group-hover:text-white/75 group-focus-visible:text-white/75 sm:mt-3">Segera hadir</span>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="border-t border-[#c9d6e3] py-16 text-muted">Belum ada kategori. Kategori yang dibuat admin akan tampil di sini.</p>
            @endif
        </div>
    </section>
</div>