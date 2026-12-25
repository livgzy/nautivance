<?php

use App\Models\Article;
use App\Models\Category;
use App\Support\CategoryFieldSchema;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::admin')] class extends Component
{
    use WithPagination;

    private const STATUSES = ['draft', 'published', 'archived'];
    private const SORTABLE = ['title', 'published_at', 'created_at'];

    // Pilihan dropdown "Status": tiga status asli + "featured" (filter artikel unggulan).
    private const STATUS_FILTERS = ['draft', 'published', 'archived', 'featured'];

    #[Url(as: 'q')]
    public string $query = '';

    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'kategori')]
    public string $categorySlug = '';

    // Locked: nilai ini cuma bisa diubah dari server (lewat sortBy), bukan dari browser.
    #[Locked]
    public string $sortField = 'created_at';

    #[Locked]
    public string $sortDirection = 'desc';

    #[Locked]
    public ?int $confirmingDeleteId = null;

    /**
     * boot() jalan di SETIAP request Livewire (render awal, klik tombol, paginasi, dst),
     * jadi sesi yang sudah kedaluwarsa / bukan admin langsung ditolak. Ini penting karena
     * request aksi masuk lewat /livewire/update, bukan lewat route halaman ini.
     */
    public function boot(): void
    {
        $this->authorizeAdmin();
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    public function search(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('query', 'status', 'categorySlug');
        $this->resetPage();
    }

    public function sortBy(string $field): void
    {
        if (! in_array($field, self::SORTABLE, true)) {
            return;
        }

        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    // Dipakai <select> urutan di tampilan HP. Format "kolom:arah", divalidasi whitelist.
    public function setSort(string $value): void
    {
        [$field, $direction] = array_pad(explode(':', $value, 2), 2, '');

        if (! in_array($field, self::SORTABLE, true) || ! in_array($direction, ['asc', 'desc'], true)) {
            return;
        }

        $this->sortField = $field;
        $this->sortDirection = $direction;
        $this->resetPage();
    }

    public function setStatus(int $id, string $status): void
    {
        $this->authorizeAdmin();

        abort_unless(in_array($status, self::STATUSES, true), 422);

        $article = Article::findOrFail($id);

        // Artikel yang sudah terbit tidak dikembalikan ke draft (draft = belum punya tanggal terbit).
        // Dicek SEBELUM status ditimpa; untuk menarik artikel dari publik gunakan "Arsipkan".
        if ($status === 'draft' && $article->status === 'published') {
            $this->dispatch('notify', message: 'Artikel yang sudah terbit tidak bisa dikembalikan ke draft. Gunakan Arsipkan.', type: 'error');

            return;
        }

        $article->status = $status;

        // Tanggal terbit otomatis: diisi saat pertama kali terbit, dan tidak berubah lagi sesudahnya.
        if ($status === 'published' && ! $article->published_at) {
            $article->published_at = now();
        }

        // Hanya artikel terbit yang boleh jadi unggulan.
        if ($status !== 'published' && $article->is_featured) {
            $article->is_featured = false;
            $article->featured_order = 0;
        }

        $article->save();

        Log::info('Admin mengubah status artikel', [
            'admin_id' => auth()->id(),
            'article_id' => $article->id,
            'status' => $status,
            'ip' => request()->ip(),
        ]);

        $this->dispatch('notify', message: 'Status artikel diperbarui.', type: 'success');
    }

    // Menambah / mencabut penanda unggulan dari menu Aksi.
    public function toggleFeatured(int $id): void
    {
        $this->authorizeAdmin();

        $article = Article::select(['id', 'status', 'is_featured', 'featured_order'])->findOrFail($id);

        if ($article->is_featured) {
            $article->update(['is_featured' => false, 'featured_order' => 0]);
            $this->dispatch('notify', message: 'Dihapus dari unggulan.', type: 'success');

            return;
        }

        if ($article->status !== 'published') {
            $this->dispatch('notify', message: 'Hanya artikel yang sudah terbit yang bisa jadi unggulan.', type: 'error');

            return;
        }

        $article->update(['is_featured' => true, 'featured_order' => (int) Article::where('is_featured', true)->max('featured_order') + 1]);

        Log::info('Admin mengunggulkan artikel', ['admin_id' => auth()->id(), 'article_id' => $id, 'ip' => request()->ip()]);

        $this->dispatch('notify', message: 'Artikel dijadikan unggulan.', type: 'success');
    }

    public function confirmDelete(int $id): void
    {
        $this->authorizeAdmin();

        // null kalau artikelnya tidak ada, jadi modal tidak terbuka untuk ID asal-asalan.
        $this->confirmingDeleteId = Article::whereKey($id)->value('id');
    }

    public function cancelDelete(): void
    {
        $this->confirmingDeleteId = null;
    }

    public function delete(): void
    {
        $this->authorizeAdmin();

        $id = $this->confirmingDeleteId;

        if (! $id) {
            return;
        }

        // Pembatas hapus massal kalau sesi admin sampai dibajak: maks 20 hapus / menit.
        $key = 'admin-delete-article:' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 20)) {
            $this->confirmingDeleteId = null;
            $this->dispatch('notify', message: 'Terlalu banyak penghapusan. Coba lagi sebentar lagi.', type: 'error');

            return;
        }

        RateLimiter::hit($key, 60);

        $article = Article::with('category')->find($id);
        $this->confirmingDeleteId = null;

        if (! $article) {
            $this->dispatch('notify', message: 'Artikel sudah tidak ada.', type: 'error');

            return;
        }

        $title = $article->title;
        $thumbnail = $article->thumbnail;
        $files = $this->uploadedFiles($article); // dibaca sebelum baris terhapus
        $images = $this->contentImages($article); // gambar di isi artikel (folder media/)

        // Nilai field tambahan ada di kolom articles.field_values, jadi ikut terhapus bersama barisnya.
        $article->delete();

        // File fisik dihapus SETELAH baris database berhasil terhapus.
        $this->deleteStoredFile($thumbnail);

        foreach ($files as $file) {
            $this->deleteStoredFile($file);
        }

        // Gambar isi artikel dihapus hanya kalau tidak dipakai artikel lain.
        foreach ($images as $image) {
            $name = basename($image);

            if (! Article::where('content', 'like', '%/storage/media/' . addcslashes($name, '\\%_') . '%')->exists()) {
                $this->deleteStoredFile($image);
            }
        }

        Log::info('Admin menghapus artikel', [
            'admin_id' => auth()->id(),
            'article_id' => $id,
            'title' => $title,
            'ip' => request()->ip(),
        ]);

        $this->dispatch('notify', message: 'Artikel berhasil dihapus.', type: 'success');
    }

    /** Path file yang diunggah lewat field berjenis file di kategori artikel ini. */
    private function uploadedFiles(Article $article): array
    {
        $keys = $article->category ? CategoryFieldSchema::fileKeys(CategoryFieldSchema::for($article->category)) : [];

        if ($keys === []) {
            return [];
        }

        $values = CategoryFieldSchema::values($article->getAttributes()['field_values'] ?? null);

        if ($values === []) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($k) => is_string($values[$k] ?? null) ? $values[$k] : null, $keys)
        ));
    }

    /** Path gambar yang disisipkan di isi artikel lewat editor (disimpan di folder media/). */
    private function contentImages(Article $article): array
    {
        if (! preg_match_all('#/storage/media/([A-Za-z0-9_-]{8,80}\.(?:jpe?g|png|gif|webp))#i', (string) $article->content, $m)) {
            return [];
        }

        return array_values(array_unique(array_map(fn ($name) => 'media/' . $name, $m[1])));
    }

    /**
     * Hanya hapus file di folder thumbnails/, resources/, dan media/ pada disk publik.
     * Menerima path ("thumbnails/x.jpg"), "/storage/thumbnails/x.jpg", atau URL penuh milik situs ini
     * (thumbnail dari form tersimpan sebagai URL penuh); URL luar dan path mencurigakan diabaikan.
     */
    private function deleteStoredFile(?string $path): void
    {
        if (blank($path) || str_contains(urldecode($path), '..')) {
            return;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            $ownHosts = array_filter([
                parse_url((string) config('app.url'), PHP_URL_HOST),
                request()->getHost(),
            ]);
            $host = parse_url($path, PHP_URL_HOST);

            if (! $host || ! in_array($host, $ownHosts, true)) {
                return;
            }

            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        // Disk 'public' butuh "thumbnails/x.jpg", bukan "/storage/thumbnails/x.jpg".
        $path = preg_replace('#^/?storage/#', '', ltrim(rawurldecode($path), '/'));

        // File premium ada di disk privat (beserta pratinjaunya), bukan di disk publik.
        if (PremiumFiles::isPremiumPath($path)) {
            PremiumFiles::delete($path);

            return;
        }

        if (str_starts_with($path, 'thumbnails/') || str_starts_with($path, 'resources/') || str_starts_with($path, 'media/')) {
            Storage::disk('public')->delete($path);
        }
    }

    /** URL gambar yang aman: http(s) atau path storage. Skema lain (javascript:, data:) ditolak. */
    private function thumbUrl(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        if (str_contains($path, '..') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
            return null;
        }

        // Upload dari form disimpan sebagai "/storage/..." (sudah berupa URL lokal).
        if (str_starts_with($path, '/')) {
            return $path;
        }

        return Storage::disk('public')->url($path);
    }

    public function with(): array
    {
        $term = Str::limit(trim($this->query), 100, '');
        $status = in_array($this->status, self::STATUS_FILTERS, true) ? $this->status : '';

        $query = Article::query()
            // Kolom `content` (longText) sengaja tidak diambil, daftar tidak membutuhkannya.
            ->select(['id', 'category_id', 'user_id', 'title', 'slug', 'thumbnail', 'status', 'is_featured', 'published_at', 'created_at'])
            ->with(['category:id,name,slug', 'author:id,name'])
            ->when($term !== '', function ($q) use ($term) {
                // Karakter wildcard LIKE (% dan _) di-escape supaya dicari apa adanya.
                $like = '%' . addcslashes($term, '\\%_') . '%';

                $q->where(fn ($q) => $q
                    ->where('title', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('excerpt', 'like', $like));
            })
            // "featured" bukan kolom status, melainkan penanda is_featured.
            ->when($status === 'featured', fn ($q) => $q->where('is_featured', true))
            ->when($status !== '' && $status !== 'featured', fn ($q) => $q->where('status', $status))
            ->when($this->categorySlug !== '', fn ($q) => $q->whereHas(
                'category',
                fn ($q) => $q->where('slug', $this->categorySlug)
            ))
            ->orderBy($this->sortField, $this->sortDirection)
            ->orderByDesc('id');

        $articles = (clone $query)->paginate(10);

        // Habis menghapus item terakhir di halaman terakhir: mundur ke halaman yang masih ada.
        if ($articles->isEmpty() && $articles->currentPage() > 1) {
            $this->setPage($articles->lastPage());
            $articles = (clone $query)->paginate(10);
        }

        $articles->getCollection()->transform(function ($article) {
            $article->setAttribute('thumb_url', $this->thumbUrl($article->thumbnail));

            return $article;
        });

        return [
            'articles' => $articles,
            'categories' => Category::orderBy('name')->get(['id', 'name', 'slug']),
            'counts' => Article::query()
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
            'deleteTitle' => $this->confirmingDeleteId
                ? Article::whereKey($this->confirmingDeleteId)->value('title')
                : null,
        ];
    }

    public function render()
    {
        return $this->view([])->title('Artikel');
    }
};
?>

<div
    x-data="{
        menu: { open: false, top: -9999, left: 0, a: null },
        openMenu(e, a) {
            if (this.menu.open && this.menu.a && this.menu.a.id === a.id) return this.menu.open = false;

            const r = e.currentTarget.getBoundingClientRect();
            this.menu.a = a;
            this.menu.left = Math.max(8, Math.min(r.right - 192, window.innerWidth - 192 - 8));
            this.menu.top = -9999;
            this.menu.open = true;

            this.$nextTick(() => {
                const mh = this.$refs.menu.offsetHeight;
                const below = window.innerHeight - r.bottom - 8;
                const above = r.top - 8;

                if (mh <= below) this.menu.top = r.bottom + 4;
                else if (mh <= above) this.menu.top = r.top - mh - 4;
                else this.menu.top = Math.max(8, window.innerHeight - mh - 8);
            });
        }
    }"
    @keydown.escape.window="menu.open = false"
    @scroll.window="menu.open = false"
    @resize.window="menu.open = false"
>
    {{-- Header + tombol tambah --}}
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-slate-500">Kelola semua artikel Nautivance: edit, terbitkan, atau hapus.</p>
        <a href="{{ route('admin.articles.add') }}" wire:navigate
           class="rounded-lg bg-[#d7a72b] px-5 py-2.5 text-sm font-extrabold text-[#10243a] transition hover:brightness-95">
            + Tambah Artikel
        </a>
    </div>

    {{-- Ringkasan --}}
    <div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach([
            ['Total', $counts->sum(), 'text-[#10243a]'],
            ['Published', $counts['published'] ?? 0, 'text-emerald-600'],
            ['Draft', $counts['draft'] ?? 0, 'text-amber-600'],
            ['Archived', $counts['archived'] ?? 0, 'text-slate-500'],
        ] as [$label, $value, $color])
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $label }}</div>
                <div class="mt-1 text-2xl font-bold {{ $color }}">{{ number_format($value) }}</div>
            </div>
        @endforeach
    </div>

    {{-- Pencarian + filter (submit, bukan live) --}}
    <form wire:submit="search" class="mb-6 flex flex-col gap-3 lg:flex-row">
        <input
            type="search"
            wire:model="query"
            maxlength="100"
            placeholder="Cari judul, slug, atau ringkasan..."
            class="flex-1 rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm focus:border-[#d7a72b] focus:outline-none focus:ring focus:ring-[#d7a72b]/40"
        >

        <select wire:model="status" class="rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm focus:border-[#d7a72b] focus:outline-none focus:ring focus:ring-[#d7a72b]/40">
            <option value="">Semua Status</option>
            <option value="published">Published</option>
            <option value="draft">Draft</option>
            <option value="archived">Archived</option>
            <option value="featured">★ Unggulan</option>
        </select>

        <select wire:model="categorySlug" class="rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm focus:border-[#d7a72b] focus:outline-none focus:ring focus:ring-[#d7a72b]/40">
            <option value="">Semua Kategori</option>
            @foreach($categories as $category)
                <option value="{{ $category->slug }}">{{ $category->name }}</option>
            @endforeach
        </select>

        <button type="submit" class="rounded-lg bg-[#0a3768] px-6 py-2.5 text-sm font-semibold text-white transition hover:bg-[#06254a]">
            Cari
        </button>

        @if($query !== '' || $status !== '' || $categorySlug !== '')
            <button type="button" wire:click="resetFilters" class="px-2 py-2.5 text-sm font-semibold text-[#33465c] hover:text-[#1474bd]">
                Reset
            </button>
        @endif
    </form>

    {{-- Tabel --}}
    <div
        wire:loading.class="opacity-50"
        wire:target="search,resetFilters,sortBy,gotoPage,nextPage,previousPage,setStatus,delete"
        class="overflow-hidden rounded-xl border border-slate-200 bg-white transition-opacity"
    >
        {{-- Desktop / tablet: tabel --}}
        <div class="hidden overflow-x-auto md:block">
            <table class="w-full min-w-[820px] text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th scope="col" aria-sort="{{ $sortField === 'title' ? ($sortDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}" class="px-4 py-3">
                            <button type="button" wire:click="sortBy('title')" class="inline-flex items-center gap-1 font-semibold uppercase hover:text-[#1474bd]">
                                Artikel
                                @if($sortField === 'title')<span aria-hidden="true">{{ $sortDirection === 'asc' ? '▲' : '▼' }}</span>@endif
                            </button>
                        </th>
                        <th scope="col" class="px-4 py-3 font-semibold">Kategori</th>
                        <th scope="col" class="px-4 py-3 font-semibold">Status</th>
                        <th scope="col" aria-sort="{{ $sortField === 'published_at' ? ($sortDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}" class="px-4 py-3">
                            <button type="button" wire:click="sortBy('published_at')" class="inline-flex items-center gap-1 font-semibold uppercase hover:text-[#1474bd]">
                                Terbit
                                @if($sortField === 'published_at')<span aria-hidden="true">{{ $sortDirection === 'asc' ? '▲' : '▼' }}</span>@endif
                            </button>
                        </th>
                        <th scope="col" class="px-4 py-3 font-semibold">Penulis</th>
                        <th scope="col" class="px-4 py-3 text-right font-semibold">Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100">
                    @forelse($articles as $article)
                        @php
                            $badge = match ($article->status) {
                                'published' => 'bg-emerald-100 text-emerald-700',
                                'draft' => 'bg-amber-100 text-amber-700',
                                default => 'bg-slate-200 text-slate-600',
                            };
                            $act = [
                                'id' => $article->id,
                                'status' => $article->status,
                                'featured' => (bool) $article->is_featured,
                                'view' => ($article->status === 'published' && Route::has('article.show')) ? route('article.show', $article->slug) : null,
                                'edit' => Route::has('admin.articles.edit') ? route('admin.articles.edit', $article->slug) : null,
                                'detail' => Route::has('admin.articles.show') ? route('admin.articles.show', $article->slug) : null,
                            ];
                        @endphp
                        <tr wire:key="article-{{ $article->id }}" class="align-middle hover:bg-slate-50">
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-3">
                                    @if($article->thumb_url)
                                        <img src="{{ $article->thumb_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                             class="h-12 w-16 flex-shrink-0 rounded object-cover">
                                    @else
                                        <div class="h-12 w-16 flex-shrink-0 rounded bg-gradient-to-br from-[#0a3768] to-[#1474bd]"></div>
                                    @endif
                                    <div class="min-w-0">
                                        <div class="line-clamp-2 font-semibold text-[#10243a]">
                                            @if($article->is_featured)<span class="mr-1 text-[#d7a72b]" title="Artikel unggulan" aria-label="Artikel unggulan">★</span>@endif{{ $article->title }}
                                        </div>
                                        <div class="truncate text-xs text-slate-400">/{{ $article->slug }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-slate-600">{{ $article->category?->name ?? '—' }}</td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $badge }}">{{ Str::ucfirst($article->status) }}</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $article->published_at?->format('d M Y') ?? '—' }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ $article->author?->name ?? '—' }}</td>
                            <td class="px-4 py-3 text-right">
                                <button type="button" data-menu-btn @click="openMenu($event, @js($act))"
                                    :aria-expanded="menu.open && menu.a && menu.a.id === {{ $article->id }}" aria-haspopup="menu" aria-label="Aksi untuk {{ $article->title }}"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-[#10243a] transition hover:bg-slate-50 focus:outline-none focus:ring focus:ring-[#d7a72b]/40">
                                    Aksi
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-12 text-center text-slate-400">
                                @if($query !== '' || $status !== '' || $categorySlug !== '')
                                    Tidak ada artikel yang cocok dengan filter.
                                @else
                                    Belum ada artikel.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- HP: daftar kartu --}}
        <div class="md:hidden">
            <div class="border-b border-slate-200 bg-slate-50 px-4 py-3">
                <label for="mobile-sort" class="sr-only">Urutkan</label>
                <select id="mobile-sort" wire:change="setSort($event.target.value)"
                    class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:border-[#d7a72b] focus:outline-none focus:ring focus:ring-[#d7a72b]/40">
                    @foreach([
                        'created_at:desc' => 'Terbaru dibuat',
                        'created_at:asc' => 'Terlama dibuat',
                        'published_at:desc' => 'Terbit terbaru',
                        'title:asc' => 'Judul A–Z',
                        'title:desc' => 'Judul Z–A',
                    ] as $value => $text)
                        <option value="{{ $value }}" @selected($sortField . ':' . $sortDirection === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </div>

            <div class="divide-y divide-slate-100">
                @forelse($articles as $article)
                    @php
                        $badge = match ($article->status) {
                            'published' => 'bg-emerald-100 text-emerald-700',
                            'draft' => 'bg-amber-100 text-amber-700',
                            default => 'bg-slate-200 text-slate-600',
                        };
                            $act = [
                                'id' => $article->id,
                                'status' => $article->status,
                                'featured' => (bool) $article->is_featured,
                                'view' => ($article->status === 'published' && Route::has('article.show')) ? route('article.show', $article->slug) : null,
                                'edit' => Route::has('admin.articles.edit') ? route('admin.articles.edit', $article->slug) : null,
                                'detail' => Route::has('admin.articles.show') ? route('admin.articles.show', $article->slug) : null,
                            ];
                    @endphp
                    <article wire:key="card-{{ $article->id }}" class="flex gap-3 p-4">
                        @if($article->thumb_url)
                            <img src="{{ $article->thumb_url }}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                 class="h-16 w-20 flex-shrink-0 rounded object-cover">
                        @else
                            <div class="h-16 w-20 flex-shrink-0 rounded bg-gradient-to-br from-[#0a3768] to-[#1474bd]"></div>
                        @endif

                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <h3 class="line-clamp-2 text-sm font-semibold text-[#10243a]">
                                    @if($article->is_featured)<span class="mr-1 text-[#d7a72b]" title="Artikel unggulan" aria-label="Artikel unggulan">★</span>@endif{{ $article->title }}
                                </h3>
                                <button type="button" data-menu-btn @click="openMenu($event, @js($act))"
                                    :aria-expanded="menu.open && menu.a && menu.a.id === {{ $article->id }}" aria-haspopup="menu" aria-label="Aksi untuk {{ $article->title }}"
                                    class="flex-shrink-0 inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-[#10243a] transition hover:bg-slate-50 focus:outline-none focus:ring focus:ring-[#d7a72b]/40">
                                    Aksi
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
                                </button>
                            </div>

                            <p class="mt-1 truncate text-xs text-slate-500">
                                {{ $article->category?->name ?? '—' }} · {{ $article->author?->name ?? '—' }}
                            </p>

                            <div class="mt-2 flex items-center gap-2 text-xs">
                                <span class="rounded-full px-2.5 py-1 font-semibold {{ $badge }}">{{ Str::ucfirst($article->status) }}</span>
                                <span class="text-slate-400">{{ $article->published_at?->format('d M Y') ?? 'Belum terbit' }}</span>
                            </div>
                        </div>
                    </article>
                @empty
                    <p class="px-4 py-12 text-center text-sm text-slate-400">
                        @if($query !== '' || $status !== '' || $categorySlug !== '')
                            Tidak ada artikel yang cocok dengan filter.
                        @else
                            Belum ada artikel.
                        @endif
                    </p>
                @endforelse
            </div>
        </div>
    </div>

    <div class="mt-6">
        {{ $articles->links(data: ['scrollTo' => false]) }}
    </div>

    {{--
        Menu Aksi: SATU untuk seluruh halaman, dipakai bersama tabel (desktop) dan kartu (HP).
        position:fixed supaya tidak terpotong overflow tabel; tinggi diukur setelah tampil.
    --}}
    <div x-cloak x-show="menu.open" x-ref="menu" x-transition.opacity.duration.100ms
        @click.outside="if (! $event.target.closest('[data-menu-btn]')) menu.open = false"
        @click="menu.open = false"
        role="menu"
        :style="`top:${menu.top}px;left:${menu.left}px`"
        class="fixed z-40 w-48 rounded-lg border border-slate-200 bg-white py-1 text-left text-sm font-semibold shadow-lg">
        <template x-if="menu.a">
            <div>
                <a x-show="menu.a.view" :href="menu.a.view" target="_blank" rel="noopener noreferrer" role="menuitem"
                    class="block px-4 py-2 text-slate-700 hover:bg-slate-50">Lihat</a>

                <a x-show="menu.a.edit" :href="menu.a.edit" target="_blank" wire:navigate role="menuitem"
                    class="block px-4 py-2 text-[#1474bd] hover:bg-slate-50">Edit</a>

                <a x-show="menu.a.detail" :href="menu.a.detail" target="_blank" wire:navigate role="menuitem"
                    class="block px-4 py-2 text-blue-500 hover:bg-slate-50">Detail</a>

                <button type="button" role="menuitem" x-show="menu.a.status === 'published'" @click="$wire.setStatus(menu.a.id, 'archived')"
                    class="block w-full px-4 py-2 text-left text-amber-600 hover:bg-slate-50">Arsipkan</button>
                <button type="button" role="menuitem" x-show="menu.a.status !== 'published'" @click="$wire.setStatus(menu.a.id, 'published')"
                    class="block w-full px-4 py-2 text-left text-emerald-600 hover:bg-slate-50">Terbitkan</button>

                <button type="button" role="menuitem" x-show="menu.a.status === 'published'" @click="$wire.toggleFeatured(menu.a.id)"
                    x-text="menu.a.featured ? '★ Hapus dari unggulan' : '☆ Jadikan unggulan'"
                    class="block w-full px-4 py-2 text-left text-[#8a6a0f] hover:bg-slate-50"></button>

                <div class="my-1 border-t border-slate-100"></div>

                <button type="button" role="menuitem" @click="$wire.confirmDelete(menu.a.id)"
                    class="block w-full px-4 py-2 text-left text-red-600 hover:bg-red-50">Hapus</button>
            </div>
        </template>
    </div>

    {{-- Modal konfirmasi hapus --}}
    @if($confirmingDeleteId)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-title"
            wire:keydown.escape.window="cancelDelete"
        >
            <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
                <h2 id="delete-title" class="font-serif text-xl font-bold text-[#10243a]">Hapus artikel ini?</h2>
                <p class="mt-2 text-sm text-slate-600">
                    Artikel <strong class="text-[#10243a]">{{ $deleteTitle }}</strong> akan dihapus permanen beserta gambar dan data
                    tambahannya. Tindakan ini tidak bisa dibatalkan.
                </p>

                <div class="mt-6 flex justify-end gap-3">
                    <button type="button" wire:click="cancelDelete" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50">
                        Batal
                    </button>
                    <button
                        type="button"
                        wire:click="delete"
                        wire:loading.attr="disabled"
                        wire:target="delete"
                        class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="delete">Ya, Hapus</span>
                        <span wire:loading wire:target="delete">Menghapus...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>