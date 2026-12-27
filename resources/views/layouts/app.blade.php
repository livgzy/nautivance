<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ $title ?? config('app.name') }}</title>
        <link rel="icon" type="image/png" href="{{ asset('nautivance-favicon.png') }}">
        <style>[x-cloak] { display: none !important; }</style>
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @livewireStyles
    </head>
    <body>
        {{-- HEADER --}}
        <header
            x-data="{ open: false }"
            @keydown.escape.window="open = false"
            @click.outside="open = false"
            class="sticky top-0 z-50 border-b border-slate-200 bg-white/95"
        >
            <div class="mx-auto flex h-[68px] w-[min(1120px,92%)] items-center justify-between gap-3 sm:h-[78px] sm:gap-6">
                <a href="{{ route('home') }}" class="flex min-w-0 items-center gap-2 font-extrabold tracking-wide text-navy sm:gap-3">
                    <img src="{{ asset('assets/images/nautivance-favicon.png') }}" alt="Nautivance logo" class="size-10 shrink-0 object-contain sm:size-13 lg:size-[64px]">
                    <span class="truncate font-serif text-lg sm:text-[22px]">NAUTIVANCE</span>
                </a>

                {{-- Navigasi desktop --}}
                <livewire:nav-category />

                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    {{-- Search link --}}
                    <a
                        href="/search"
                        aria-label="Search"
                        class="inline-flex size-11 items-center justify-center rounded-lg text-navy transition hover:bg-slate-100 hover:text-ocean"
                    >
                        <x-lucide-search class="size-5" stroke-width="2"/>
                    </a>

                    {{-- Hamburger --}}
                    <button 
                        type="button" @click="open = !open" :aria-expanded="open.toString()" 
                        aria-controls="mobile-menu" :aria-label="open ? 'Tutup menu navigasi' : 'Buka menu navigasi'" 
                        class="inline-flex size-11 items-center justify-center rounded-lg text-navy transition hover:bg-slate-100 lg:hidden" 
                    > 
                        <x-lucide-menu x-show="!open" class="size-6" stroke-width="2" /> 
                        <x-lucide-x x-show="open" x-cloak class="size-6" stroke-width="2"/> 
                    </button>
                </div>
            </div>

            {{-- Menu HP & tablet --}}
            <div id="mobile-menu" x-show="open" x-cloak
                class="absolute inset-x-0 top-full max-h-[80dvh] overflow-y-auto border-b border-slate-200 bg-white shadow-lg lg:hidden">
                <div class="mx-auto w-[min(1120px,92%)] py-3">
                    <livewire:nav-category mobile />
                </div>
            </div>
        </header>


        {{ $slot }}

        {{-- FOOTER --}}
        <footer class="relative isolate overflow-hidden bg-[#041b36] text-[#c6d4e2]">
            {{-- Kontur kedalaman laut — sama dengan hero & premium --}}
            <svg viewBox="0 0 800 800" class="pointer-events-none absolute -right-52 -top-48 -z-10 h-[720px] w-[720px] text-white opacity-[.08]" aria-hidden="true" focusable="false">
                <g fill="none" stroke="currentColor" stroke-width="1.2" filter="url(#nv-wobble)">
                    @foreach(range(1, 12) as $ring)
                        <circle cx="400" cy="400" r="{{ 30 * $ring }}" />
                    @endforeach
                </g>
            </svg>
            <div class="absolute inset-x-0 top-0 h-px bg-gradient-to-r from-transparent via-gold/60 to-transparent" aria-hidden="true"></div>

            <div class="mx-auto w-[min(1120px,92%)] pb-8 pt-14 sm:pt-20">
                {{-- Baris atas: brand + kolom link --}}
                <div class="grid gap-10 sm:grid-cols-2 lg:grid-cols-12 lg:gap-8">
                    {{-- Brand --}}
                    <div class="lg:col-span-5">
                        <a href="{{ route('home') }}" class="inline-flex items-center gap-3 font-extrabold tracking-wide text-white">
                            <img src="{{ asset('assets/images/nautivance-favicon.png') }}" alt="Nautivance logo" class="size-10 shrink-0 object-contain sm:size-12">
                            <span class="font-serif text-xl sm:text-2xl">NAUTIVANCE</span>
                        </a>
                        <p class="mt-4 max-w-[36ch] text-sm leading-relaxed text-white/65 sm:text-base">
                            Advance Your Maritime Career. Practical guides, education opportunities, and professional resources for the next generation of maritime professionals.
                        </p>
                        <p class="mt-5 inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3.5 py-1.5 text-xs font-semibold text-white/75">
                            <span class="size-1.5 rounded-full bg-gold" aria-hidden="true"></span>
                            Maritime career, education &amp; opportunities
                        </p>
                    </div>

                    {{-- Explore --}}
                    <nav class="lg:col-span-2" aria-label="Explore">
                        <h2 class="font-sans text-xs font-bold uppercase tracking-[0.18em] text-gold">Explore</h2>
                        <ul class="mt-4 space-y-2.5 text-sm">
                            <li><a href="{{ route('home') }}" class="transition hover:text-white">Home</a></li>
                            <li><a href="/search" class="transition hover:text-white">Search</a></li>
                            @if(Route::has('categories.index'))
                                <li><a href="{{ route('categories.index') }}" class="transition hover:text-white">Categories</a></li>
                            @endif
                        </ul>
                    </nav>

                    {{-- Company --}}
                    <nav class="lg:col-span-2" aria-label="Company">
                        <h2 class="font-sans text-xs font-bold uppercase tracking-[0.18em] text-gold">Company</h2>
                        <ul class="mt-4 space-y-2.5 text-sm">
                            <li>
                                <a href="{{ Route::has('about-us') ? route('about-us') : '/about-us' }}"
                                    class="group inline-flex items-center gap-2 font-semibold text-white transition hover:text-gold">
                                    About Us
                                    <svg viewBox="0 0 20 20" class="size-3.5 transition-transform group-hover:translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5"/></svg>
                                </a>
                            </li>
                            <li><a href="/contact" class="transition hover:text-white">Contact</a></li>
                        </ul>
                    </nav>

                    {{-- Connect --}}
                    <div class="lg:col-span-3">
                        <h2 class="font-sans text-xs font-bold uppercase tracking-[0.18em] text-gold">Connect</h2>
                        <p class="mt-4 text-sm text-white/65">Ikuti kabar terbaru dan diskusi seputar dunia maritim.</p>
                        <div class="mt-4 flex gap-2.5">
                            <a href="#" aria-label="Instagram" class="grid size-10 place-items-center rounded-lg border border-white/15 bg-white/5 text-white transition hover:border-gold hover:bg-gold hover:text-ink">
                                <x-lucide-instagram class="size-5" stroke-width="1.8" />
                            </a>
                            <a href="#" aria-label="LinkedIn" class="grid size-10 place-items-center rounded-lg border border-white/15 bg-white/5 text-white transition hover:border-gold hover:bg-gold hover:text-ink">
                                <x-lucide-linkedin class="size-5" stroke-width="1.8" />
                            </a>
                            <a href="#" aria-label="YouTube" class="grid size-10 place-items-center rounded-lg border border-white/15 bg-white/5 text-white transition hover:border-gold hover:bg-gold hover:text-ink">
                                <x-lucide-youtube class="size-5" stroke-width="1.8" />
                            </a>
                        </div>
                    </div>
                </div>

                {{-- Baris bawah --}}
                <div class="mt-12 flex flex-col gap-3 border-t border-white/12 pt-6 text-xs text-white/55 sm:flex-row sm:items-center sm:justify-between sm:text-sm">
                    <p>© {{ date('Y') }} <strong class="font-semibold text-white/80">Nautivance</strong>. All rights reserved.</p>
                    <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span>Career</span><span class="text-gold/60" aria-hidden="true">•</span>
                        <span>Education</span><span class="text-gold/60" aria-hidden="true">•</span>
                        <span>Opportunities</span><span class="text-gold/60" aria-hidden="true">•</span>
                        <span>Resources</span>
                    </p>
                </div>
            </div>
        </footer>
        @persist('chatbot')
            <livewire:chatbot />
        @endpersist
        @livewireScripts
    </body>
</html>