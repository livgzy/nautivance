<?php

use App\Models\Article;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Pengaturan Home')] class extends Component
{
    // Nilai <select> "Tambah". Hanya input; divalidasi ulang di add().
    public string $newArticleId = '';
    public string $newCategoryId = '';

    // Urutan yang SEDANG DISUSUN (belum disimpan ke database).
    // Locked: hanya server yang boleh mengubahnya, bukan payload dari browser.
    #[Locked]
    public array $articleOrder = [];

    #[Locked]
    public array $categoryOrder = [];

    // Dicek di SETIAP request Livewire (drag, simpan, tambah, lepas semuanya lewat /livewire/update).
    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    public function mount(): void
    {
        $this->articleOrder = $this->savedIds(Article::class);
        $this->categoryOrder = $this->savedIds(Category::class);
    }

    // ---------- Data untuk tampilan ----------

    // Daftar artikel unggulan, diurutkan menurut urutan yang sedang disusun.
    #[Computed]
    public function articles()
    {
        $items = Article::query()
            ->with('category:id,name')
            ->where('is_featured', true)
            ->select('id', 'category_id', 'title', 'status')
            ->get()->keyBy('id');

        return collect($this->pending('article'))->map(fn ($id) => $items[$id] ?? null)->filter()->values();
    }

    #[Computed]
    public function categories()
    {
        $items = Category::query()
            ->where('is_featured', true)
            ->select('id', 'name', 'slug')
            ->get()->keyBy('id');

        return collect($this->pending('category'))->map(fn ($id) => $items[$id] ?? null)->filter()->values();
    }

    // true kalau urutan di layar berbeda dari yang tersimpan -> tombol "Ubah Urutan" muncul.
    #[Computed]
    public function articlesDirty(): bool
    {
        return $this->pending('article') !== $this->savedIds(Article::class);
    }

    #[Computed]
    public function categoriesDirty(): bool
    {
        return $this->pending('category') !== $this->savedIds(Category::class);
    }

    // Kandidat tambah: artikel terbit yang belum unggulan (kolom content tidak diambil).
    #[Computed]
    public function articleCandidates()
    {
        return Article::query()
            ->where('status', 'published')->where('is_featured', false)
            ->select('id', 'title')
            ->latest('published_at')
            ->limit(100)
            ->get();
    }

    #[Computed]
    public function categoryCandidates()
    {
        return Category::where('is_featured', false)->orderBy('name')->get(['id', 'name']);
    }

    // ---------- Drag & drop (wire:sort) : hanya mengubah urutan di layar ----------

    public function sortArticle($item, $position): void
    {
        $this->reorder('article', (int) $item, (int) $position);
    }

    public function sortCategory($item, $position): void
    {
        $this->reorder('category', (int) $item, (int) $position);
    }

    // Alternatif keyboard: panah atas/bawah pada pegangan seret.
    public function move(string $type, int $id, string $direction): void
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            return;
        }

        $from = array_search($id, $this->pending($type), true);

        if ($from !== false) {
            $this->reorder($type, $id, $direction === 'up' ? $from - 1 : $from + 1);
        }
    }

    // ---------- Simpan / batal ----------

    public function saveOrder(string $type): void
    {
        if (! $this->allow() || ! ($model = $this->modelFor($type))) {
            return;
        }

        $ids = $this->pending($type);

        DB::transaction(function () use ($model, $ids) {
            // Kunci baris unggulan supaya dua admin tidak menyimpan urutan bersamaan.
            $model::where('is_featured', true)->lockForUpdate()->pluck('id');

            foreach ($ids as $pos => $id) {
                $model::whereKey($id)->where('is_featured', true)->update(['featured_order' => $pos + 1]);
            }
        });

        $this->setPending($type, $ids);
        $this->log('reordered', $type);
        $this->dispatch('notify', message: 'Urutan disimpan.', type: 'success');
    }

    public function cancelOrder(string $type): void
    {
        if ($model = $this->modelFor($type)) {
            $this->setPending($type, $this->savedIds($model));
        }
    }

    // ---------- Tambah / lepas ----------

    public function add(string $type): void
    {
        if (! $this->allow()) {
            return;
        }

        if ($type === 'article') {
            $article = Article::where('status', 'published')->where('is_featured', false)->find((int) $this->newArticleId);

            if (! $article) {
                $this->dispatch('notify', message: 'Pilih artikel terbit yang belum unggulan.', type: 'error');

                return;
            }

            $article->forceFill(['is_featured' => true, 'featured_order' => (int) Article::where('is_featured', true)->max('featured_order') + 1])->save();
            $this->newArticleId = '';
        } elseif ($type === 'category') {
            $category = Category::where('is_featured', false)->find((int) $this->newCategoryId);

            if (! $category) {
                $this->dispatch('notify', message: 'Pilih kategori yang belum unggulan.', type: 'error');

                return;
            }

            $category->forceFill(['is_featured' => true, 'featured_order' => (int) Category::where('is_featured', true)->max('featured_order') + 1])->save();
            $this->newCategoryId = '';
        } else {
            return;
        }

        $this->log('added', $type);
        $this->dispatch('notify', message: 'Ditambahkan ke unggulan (di urutan paling akhir).', type: 'success');
    }

    public function remove(string $type, int $id): void
    {
        if (! $this->allow() || ! ($model = $this->modelFor($type))) {
            return;
        }

        // Urutan yang sedang disusun dipertahankan, hanya item ini yang dibuang.
        $keep = array_values(array_diff($this->pending($type), [$id]));

        DB::transaction(function () use ($model, $id) {
            $model::whereKey($id)->update(['is_featured' => false, 'featured_order' => 0]);

            // Nomori ulang yang tersimpan 1..n supaya tidak ada celah.
            $model::where('is_featured', true)
                ->orderBy('featured_order')->orderBy('id')
                ->pluck('id')
                ->each(fn ($itemId, $pos) => $model::whereKey($itemId)->update(['featured_order' => $pos + 1]));
        });

        $this->setPending($type, $keep);
        $this->log('removed', $type, $id);
        $this->dispatch('notify', message: 'Dilepas dari unggulan.', type: 'success');
    }

    // ---------- Internal ----------

    // Whitelist tipe -> model; nilai lain dari browser ditolak.
    private function modelFor(string $type): ?string
    {
        return match ($type) {
            'article' => Article::class,
            'category' => Category::class,
            default => null,
        };
    }

    // Urutan yang tersimpan di database.
    private function savedIds(string $model): array
    {
        return $model::where('is_featured', true)
            ->orderBy('featured_order')->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    // Urutan di layar yang sudah dicocokkan dengan database: id yang sudah tidak unggulan dibuang,
    // id baru (mis. ditambah admin lain) ditaruh di akhir.
    private function pending(string $type): array
    {
        $saved = $this->savedIds($this->modelFor($type));
        $order = $type === 'article' ? $this->articleOrder : $this->categoryOrder;

        $order = array_values(array_filter($order, fn ($id) => in_array($id, $saved, true)));

        return array_values(array_merge($order, array_diff($saved, $order)));
    }

    private function setPending(string $type, array $ids): void
    {
        $ids = array_values(array_map('intval', $ids));

        if ($type === 'article') {
            $this->articleOrder = $ids;
        } else {
            $this->categoryOrder = $ids;
        }
    }

    private function reorder(string $type, int $id, int $position): void
    {
        if (! $this->modelFor($type)) {
            return;
        }

        $ids = $this->pending($type);
        $from = array_search($id, $ids, true);

        if ($from === false) {
            return;
        }

        array_splice($ids, $from, 1);
        array_splice($ids, max(0, min($position, count($ids))), 0, [$id]);

        $this->setPending($type, $ids);
    }

    // Pembatas laju: 60 aksi simpan/tambah/lepas per menit per admin.
    private function allow(): bool
    {
        $key = 'admin-home-settings|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 60)) {
            $this->dispatch('notify', message: 'Terlalu banyak aksi. Coba lagi sebentar lagi.', type: 'error');

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    private function log(string $action, string $type, ?int $id = null): void
    {
        Log::info("admin.featured.{$action}", ['admin_id' => auth()->id(), 'type' => $type, 'id' => $id, 'ip' => request()->ip()]);
    }
};
?>

@php
    $handle = 'inline-flex size-9 shrink-0 cursor-grab touch-none items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-400 transition hover:bg-slate-50 hover:text-slate-600 active:cursor-grabbing focus:outline-none focus:ring focus:ring-[#d7a72b]/40';
    $removeBtn = 'inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-red-600 transition hover:bg-red-50';
    $select = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-base focus:border-[#d7a72b] focus:outline-none focus:ring focus:ring-[#d7a72b]/40 sm:text-sm';
    $addBtn = 'rounded-lg bg-[#0a3768] px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-[#06254a] disabled:opacity-60';
@endphp

<div class="space-y-8">
    <div>
        <h1 class="font-serif text-2xl font-bold text-[#10243a]">Pengaturan Home</h1>
        <p class="text-sm text-slate-500">Seret <span aria-hidden="true">⠿</span> untuk mengatur urutan artikel dan kategori yang ditonjolkan di halaman depan. Urutan teratas tampil paling dulu.</p>
    </div>

    {{-- ===================== ARTIKEL UNGGULAN ===================== --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-6" wire:loading.class="opacity-60" wire:target="add,remove,saveOrder">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">Artikel unggulan</h2>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold tabular-nums text-slate-600">{{ $this->articles->count() }} artikel</span>
        </div>

        @if($this->articles->isNotEmpty())
            <ol wire:sort="sortArticle" class="divide-y divide-slate-100">
                @foreach($this->articles as $i => $article)
                    <li wire:key="fa-{{ $article->id }}" wire:sort:item="{{ $article->id }}" class="flex items-center gap-3 bg-white py-3">
                        <button type="button" wire:sort:handle class="{{ $handle }}"
                            @keydown.arrow-up.prevent="$wire.move('article', {{ $article->id }}, 'up')"
                            @keydown.arrow-down.prevent="$wire.move('article', {{ $article->id }}, 'down')"
                            aria-label="Geser {{ $article->title }}. Seret, atau tekan panah atas dan bawah.">
                            <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M7 4a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zM7 8.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zM7 13a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3z"/></svg>
                        </button>

                        <span class="w-5 shrink-0 text-center text-sm font-bold tabular-nums text-slate-400">{{ $i + 1 }}</span>

                        <div class="min-w-0 flex-1">
                            <p class="line-clamp-2 font-semibold text-[#10243a] sm:line-clamp-1">{{ $article->title }}</p>
                            <p class="text-xs text-slate-500">
                                {{ $article->category?->name ?? 'Tanpa kategori' }}
                                @if($article->status !== 'published')
                                    · <span class="font-semibold text-amber-600">bukan terbit, tidak tampil di home</span>
                                @endif
                            </p>
                        </div>

                        <button type="button" wire:click="remove('article', {{ $article->id }})"
                            wire:confirm="Lepas '{{ $article->title }}' dari unggulan?"
                            aria-label="Lepas {{ $article->title }}" class="{{ $removeBtn }}">&times;</button>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="py-8 text-center text-sm text-slate-400">Belum ada artikel unggulan.</p>
        @endif

        {{-- Muncul hanya kalau urutan di layar berbeda dari yang tersimpan --}}
        @if($this->articlesDirty)
            <div class="mt-4 flex flex-col gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 sm:flex-row sm:items-center sm:justify-between" role="status">
                <p class="text-sm font-semibold text-amber-800">Urutan diubah dan belum disimpan.</p>
                <div class="flex gap-2">
                    <button type="button" wire:click="cancelOrder('article')" class="flex-1 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50 sm:flex-none">Batal</button>
                    <button type="button" wire:click="saveOrder('article')" wire:loading.attr="disabled" wire:target="saveOrder"
                        class="flex-1 rounded-lg bg-[#d7a72b] px-4 py-2 text-sm font-extrabold text-[#10243a] transition hover:brightness-95 disabled:opacity-60 sm:flex-none">
                        <span wire:loading.remove wire:target="saveOrder">Ubah Urutan</span>
                        <span wire:loading wire:target="saveOrder">Menyimpan...</span>
                    </button>
                </div>
            </div>
        @endif

        <form wire:submit="add('article')" class="mt-4 flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row">
            <label for="new-article" class="sr-only">Tambah artikel unggulan</label>
            <select id="new-article" wire:model="newArticleId" class="{{ $select }}">
                <option value="">— Pilih artikel terbit —</option>
                @foreach($this->articleCandidates as $candidate)
                    <option value="{{ $candidate->id }}">{{ \Illuminate\Support\Str::limit($candidate->title, 80) }}</option>
                @endforeach
            </select>
            <button type="submit" wire:loading.attr="disabled" wire:target="add" class="{{ $addBtn }} sm:shrink-0">+ Tambah</button>
        </form>
    </section>

    {{-- ===================== KATEGORI UNGGULAN ===================== --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-6" wire:loading.class="opacity-60" wire:target="add,remove,saveOrder">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">Kategori unggulan</h2>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold tabular-nums text-slate-600">{{ $this->categories->count() }} kategori</span>
        </div>

        @if($this->categories->isNotEmpty())
            <ol wire:sort="sortCategory" class="divide-y divide-slate-100">
                @foreach($this->categories as $i => $category)
                    <li wire:key="fc-{{ $category->id }}" wire:sort:item="{{ $category->id }}" class="flex items-center gap-3 bg-white py-3">
                        <button type="button" wire:sort:handle class="{{ $handle }}"
                            @keydown.arrow-up.prevent="$wire.move('category', {{ $category->id }}, 'up')"
                            @keydown.arrow-down.prevent="$wire.move('category', {{ $category->id }}, 'down')"
                            aria-label="Geser {{ $category->name }}. Seret, atau tekan panah atas dan bawah.">
                            <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M7 4a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zM7 8.5a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3zM7 13a1.5 1.5 0 110 3 1.5 1.5 0 010-3zm6 0a1.5 1.5 0 110 3 1.5 1.5 0 010-3z"/></svg>
                        </button>

                        <span class="w-5 shrink-0 text-center text-sm font-bold tabular-nums text-slate-400">{{ $i + 1 }}</span>

                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold text-[#10243a]">{{ $category->name }}</p>
                            <p class="truncate font-mono text-xs text-slate-500">/{{ $category->slug }}</p>
                        </div>

                        <button type="button" wire:click="remove('category', {{ $category->id }})"
                            wire:confirm="Lepas '{{ $category->name }}' dari unggulan?"
                            aria-label="Lepas {{ $category->name }}" class="{{ $removeBtn }}">&times;</button>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="py-8 text-center text-sm text-slate-400">Belum ada kategori unggulan.</p>
        @endif

        @if($this->categoriesDirty)
            <div class="mt-4 flex flex-col gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 sm:flex-row sm:items-center sm:justify-between" role="status">
                <p class="text-sm font-semibold text-amber-800">Urutan diubah dan belum disimpan.</p>
                <div class="flex gap-2">
                    <button type="button" wire:click="cancelOrder('category')" class="flex-1 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50 sm:flex-none">Batal</button>
                    <button type="button" wire:click="saveOrder('category')" wire:loading.attr="disabled" wire:target="saveOrder"
                        class="flex-1 rounded-lg bg-[#d7a72b] px-4 py-2 text-sm font-extrabold text-[#10243a] transition hover:brightness-95 disabled:opacity-60 sm:flex-none">
                        <span wire:loading.remove wire:target="saveOrder">Ubah Urutan</span>
                        <span wire:loading wire:target="saveOrder">Menyimpan...</span>
                    </button>
                </div>
            </div>
        @endif

        <form wire:submit="add('category')" class="mt-4 flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row">
            <label for="new-category" class="sr-only">Tambah kategori unggulan</label>
            <select id="new-category" wire:model="newCategoryId" class="{{ $select }}">
                <option value="">— Pilih kategori —</option>
                @foreach($this->categoryCandidates as $candidate)
                    <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                @endforeach
            </select>
            <button type="submit" wire:loading.attr="disabled" wire:target="add" class="{{ $addBtn }} sm:shrink-0">+ Tambah</button>
        </form>
    </section>
</div>