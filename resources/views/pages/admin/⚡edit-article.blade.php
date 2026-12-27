<?php

use App\Models\Article;
use App\Models\Category;
use App\Support\CategoryFieldSchema;
use App\Support\EditorImages;
use App\Support\HtmlCleaner;
use App\Support\PremiumFiles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts::admin')] #[Title('Edit Artikel')] class extends Component
{
    use WithFileUploads;

    private const STATUSES = ['draft', 'published', 'archived'];

    // Artikel dari route. Locked: browser tidak bisa menggantinya ke artikel lain lewat payload Livewire.
    #[Locked]
    public Article $article;

    // Kategori artikel saat form dibuka (untuk mendeteksi pergantian kategori).
    #[Locked]
    public int $originalCategoryId = 0;

    // Waktu artikel terakhir diubah saat form dibuka: kalau berbeda saat simpan, berarti admin lain sudah mengubahnya.
    #[Locked]
    public int $loadedAt = 0;

    // ---- umum
    public string $categoryId = '';
    public string $title = '';
    public string $slug = '';
    public string $excerpt = '';
    public string $content = '';
    public string $status = 'draft';
    public bool $featured = false;
    public $thumbnail;
    public bool $removeThumbnail = false;

    // ---- field tambahan: nama & jenis diatur di halaman Kategori, di sini hanya nilainya
    public array $customValues = []; // customValues[key] = isi
    public array $uploads = [];      // uploads[key] = file baru (field berjenis file)
    public array $editorImages = []; // editorImages[id] = gambar dari editor, ditahan sampai artikel disimpan
    public array $clearFiles = [];   // clearFiles[key] = true -> file lama dihapus (hanya field tidak wajib)

    // Dicek di SETIAP request Livewire (simpan, upload, ganti kategori, dst), bukan hanya saat halaman dibuka.
    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    public function mount(Article $article): void
    {
        $this->article = $article;

        $this->categoryId = (string) $article->category_id;
        $this->originalCategoryId = (int) $article->category_id;
        $this->title = (string) $article->title;
        $this->slug = (string) $article->slug;
        $this->excerpt = (string) $article->excerpt;
        $this->content = (string) $article->content;
        $this->status = in_array($article->status, self::STATUSES, true) ? $article->status : 'draft';
        $this->featured = (bool) $article->is_featured;
        $this->loadedAt = $article->updated_at?->getTimestamp() ?? 0;

        $this->loadValues();
    }

    // ---------- Data untuk tampilan ----------

    #[Computed]
    public function categories()
    {
        return Category::orderBy('name')->get();
    }

    // true kalau kategori diganti: isian kategori lama dibuang saat disimpan.
    #[Computed]
    public function categoryChanged(): bool
    {
        return $this->categoryId !== '' && (int) $this->categoryId !== $this->originalCategoryId;
    }

    // Field milik kategori terpilih, dibaca dari database (bukan dari input browser).
    #[Computed]
    public function customDefs(): array
    {
        if ($this->categoryId === '') {
            return [];
        }

        $category = $this->categories->firstWhere('id', (int) $this->categoryId);

        return $category ? CategoryFieldSchema::for($category) : [];
    }

    // Isi yang tersimpan untuk artikel ini (kosong kalau kategori diganti, karena isian lama dibuang).
    #[Computed]
    public function storedValues(): array
    {
        if ($this->categoryChanged) {
            return [];
        }

        return CategoryFieldSchema::values($this->article->getAttributes()['field_values'] ?? null);
    }

    // File yang sudah tersimpan: key => path.
    #[Computed]
    public function existingFiles(): array
    {
        $files = [];

        foreach (CategoryFieldSchema::fileKeys($this->customDefs) as $key) {
            $path = $this->storedValues[$key] ?? null;

            if (is_string($path) && $path !== '') {
                $files[$key] = $path;
            }
        }

        return $files;
    }

    // Key field file yang tercatat di database tetapi filenya tidak ada di penyimpanan
    // (mis. folder storage terhapus saat deploy). Untuk menampilkan catatan "unggah ulang".
    #[Computed]
    public function missingFiles(): array
    {
        return array_keys(array_filter($this->existingFiles, fn ($path) => ! PremiumFiles::exists($path)));
    }

    // ---------- Interaksi form ----------

    // Slug TIDAK ikut berubah saat judul diubah (supaya URL lama tidak putus). Tombol ini membuatnya ulang.
    public function regenerateSlug(): void
    {
        $this->slug = Str::slug($this->title);
    }

    // Hanya artikel terbit yang boleh jadi unggulan.
    public function updatedStatus(): void
    {
        if ($this->status !== 'published') {
            $this->featured = false;
        }
    }

    public function updatedCategoryId(): void
    {
        $this->resetValidation();
        unset($this->categoryChanged, $this->customDefs, $this->storedValues, $this->existingFiles, $this->missingFiles);

        // Isian kategori lama dibuang; kalau kembali ke kategori semula, isian tersimpan dimuat lagi.
        $this->loadValues();
    }

    // Validasi file begitu dipilih; file yang ditolak langsung dibuang dari memori form.
    public function updatedThumbnail(): void
    {
        try {
            $this->validateOnly('thumbnail', ['thumbnail' => $this->thumbnailRules()]);
        } catch (ValidationException $e) {
            $this->reset('thumbnail');

            throw $e;
        }

        $this->removeThumbnail = false;
    }

    // $key = key field. Hanya field berjenis file milik kategori terpilih yang diterima.
    // Gambar dari editor: ditahan sebagai upload sementara, baru disimpan permanen saat artikel disimpan.
    public function updatedEditorImages($value, $key): void
    {
        $key = strtolower((string) $key);

        if (! EditorImages::validId($key)) {
            $this->editorImages = [];

            return;
        }

        try {
            $this->validateOnly("editorImages.$key", ["editorImages.$key" => EditorImages::RULES], ["editorImages.$key.image" => 'File harus berupa gambar.', "editorImages.$key.mimes" => 'Gambar harus JPG, PNG, WebP, atau GIF.', "editorImages.$key.max" => 'Ukuran gambar maksimal 2 MB.']);
        } catch (ValidationException $e) {
            unset($this->editorImages[$key]);
            $this->resetErrorBag("editorImages.$key");
            $this->addError('content', 'Gambar ditolak: ' . collect($e->errors())->flatten()->first());
            $this->dispatch('editor-image-rejected', id: $key);
        }
    }

    public function updatedUploads($value, $key): void
    {
        $key = (string) $key;
        $rules = CategoryFieldSchema::fileRules($this->customDefs);

        if (! isset($rules["uploads.$key"])) {
            unset($this->uploads[$key]);

            return;
        }

        try {
            $this->validateOnly("uploads.$key", ["uploads.$key" => ['nullable', ...array_slice($rules["uploads.$key"], 1)]], $this->messages(), $this->validationAttributes());
        } catch (ValidationException $e) {
            unset($this->uploads[$key]);

            throw $e;
        }

        unset($this->clearFiles[$key]);
    }

    // ---------- Validasi ----------

    private function thumbnailRules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'];
    }

    protected function rules(): array
    {
        return [
            'categoryId' => ['required', 'integer', Rule::exists('categories', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('articles', 'slug')->ignore($this->article->id)],
            'excerpt' => ['required', 'string', 'max:300'],
            'content' => ['required', 'string', 'max:200000'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'featured' => ['boolean'],
            'removeThumbnail' => ['boolean'],
            'thumbnail' => $this->thumbnailRules(),
        ]
            + CategoryFieldSchema::rules($this->customDefs, 'customValues', $this->storedValues)
            + CategoryFieldSchema::fileRules($this->customDefs, 'uploads', $this->existingFiles, $this->clearFiles);
    }

    protected function messages(): array
    {
        return [
            'slug.regex' => 'Slug hanya huruf kecil, angka, dan tanda hubung.',
            'slug.unique' => 'Slug sudah dipakai artikel lain.',
        ] + CategoryFieldSchema::messages();
    }

    protected function validationAttributes(): array
    {
        return [
            'categoryId' => 'kategori',
            'title' => 'judul',
            'excerpt' => 'ringkasan',
            'content' => 'isi artikel',
        ] + CategoryFieldSchema::labels($this->customDefs);
    }

    // ---------- Simpan ----------

    public function save()
    {
        if (! $this->allow()) {
            return;
        }

        $this->title = trim($this->title);
        $this->slug = Str::slug($this->slug);
        $this->excerpt = trim($this->excerpt);

        $this->validate();

        // Gambar baru di editor masih berupa alamat sementara (blob:). Ganti dengan alamat permanen sekarang;
        // filenya baru ditulis ke storage di dalam transaksi di bawah.
        [$html, $imagePlan, $imagesMissing] = EditorImages::resolve($this->content, $this->editorImages);

        if ($imagesMissing) {
            $this->addError('content', 'Ada gambar yang belum selesai diunggah atau tidak valid. Tunggu sebentar, atau hapus gambar itu lalu sisipkan lagi.');

            return;
        }

        // Bersihkan HTML dari editor (buang script, handler on*, javascript:, dst) sebelum disimpan.
        $clean = HtmlCleaner::clean($html);

        if (trim(strip_tags($clean, '<img>')) === '') {
            $this->addError('content', 'Isi artikel tidak boleh kosong.');

            return;
        }

        $category = Category::findOrFail((int) $this->categoryId);
        $defs = $this->customDefs;
        $newFiles = [];   // file baru: dihapus lagi kalau penyimpanan gagal
        $trash = [];      // file lama: dihapus HANYA setelah database berhasil diubah
        $stale = false;

        try {
            DB::transaction(function () use ($clean, $category, $defs, $imagePlan, &$newFiles, &$trash, &$stale) {
                // Kunci baris artikel supaya dua admin tidak menyimpan bersamaan.
                $article = Article::whereKey($this->article->id)->lockForUpdate()->firstOrFail();

                if (($article->updated_at?->getTimestamp() ?? 0) !== $this->loadedAt) {
                    $stale = true;

                    return;
                }

                $id = $article->id;

                // Gambar baru dari editor: baru sekarang ditulis ke storage.
                EditorImages::store($imagePlan, $newFiles);

                // Thumbnail: ganti, hapus, atau biarkan.
                $thumb = $article->thumbnail;

                if ($this->thumbnail) {
                    $stored = $this->thumbnail->store('thumbnails', 'public');
                    $newFiles[] = $stored;
                    $trash[] = $thumb;
                    $thumb = Storage::disk('public')->url($stored);
                } elseif ($this->removeThumbnail) {
                    $trash[] = $thumb;
                    $thumb = null;
                }

                // Isian field tambahan. Nilai lama dibaca ulang dari database (bukan dari state form).
                $oldValues = CategoryFieldSchema::values($article->getAttributes()['field_values'] ?? null);
                $sameCategory = (int) $article->category_id === $category->id;

                $values = CategoryFieldSchema::clean($defs, $this->customValues);

                if ($sameCategory) {
                    // Key lama di luar definisi (mis. sisa data sebelum field dibuat) dipertahankan.
                    $orphans = array_diff_key($oldValues, array_flip(array_column($defs, 'key')));
                    $values = array_merge($orphans, $values);
                }

                // Field berjenis file: ganti, hapus, atau biarkan.
                foreach (CategoryFieldSchema::fileKeys($defs) as $key) {
                    $oldPath = $sameCategory && is_string($oldValues[$key] ?? null) && $oldValues[$key] !== '' ? $oldValues[$key] : null;

                    if (! empty($this->uploads[$key])) {
                        $path = $this->uploads[$key]->store('resources', 'public');
                        $newFiles[] = $path;
                        $values[$key] = $path;
                        $trash[] = $oldPath;
                    } elseif ($oldPath !== null && empty($this->clearFiles[$key])) {
                        $values[$key] = $oldPath;
                    } else {
                        $trash[] = $oldPath;
                    }
                }

                // Kategori diganti: file milik field kategori lama ikut dibuang (setelah commit).
                if (! $sameCategory) {
                    $oldCategory = Category::find($article->category_id);

                    foreach ($oldCategory ? CategoryFieldSchema::fileKeys(CategoryFieldSchema::for($oldCategory)) : [] as $key) {
                        if (is_string($oldValues[$key] ?? null)) {
                            $trash[] = $oldValues[$key];
                        }
                    }
                }

                // Unggulan hanya untuk artikel terbit; artikel yang baru diunggulkan masuk di urutan terakhir.
                $featured = $this->featured && $this->status === 'published';
                $order = ! $featured ? 0 : ($article->is_featured
                    ? (int) $article->featured_order
                    : (int) Article::where('is_featured', true)->max('featured_order') + 1);

                $article->forceFill([
                    'category_id' => $category->id,
                    'title' => $this->title,
                    'slug' => $this->slug,
                    'excerpt' => $this->excerpt,
                    'content' => $clean,
                    'status' => $this->status,
                    'thumbnail' => $thumb,
                    'field_values' => CategoryFieldSchema::toStorage($article, $values),
                    'is_featured' => $featured,
                    'featured_order' => $order,
                    'published_at' => $article->published_at ?? ($this->status === 'published' ? now() : null),
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            $this->discard($newFiles);
            $this->addError('slug', 'Slug sudah dipakai artikel lain.');

            return;
        } catch (\Throwable $e) {
            $this->discard($newFiles);

            throw $e;
        }

        if ($stale) {
            $this->discard($newFiles);
            $this->dispatch('notify', message: 'Artikel ini baru saja diubah admin lain. Muat ulang halaman untuk melihat versi terbaru.', type: 'error');

            return;
        }

        // Artikel berbayar: file baru dari form dipindah ke penyimpanan privat dan pratinjaunya dibuat.
        // Artikel gratis: tidak ada yang berubah. Kegagalan di sini dicatat, bukan menggagalkan simpan.
        try {
            PremiumFiles::sync($this->article->id);
        } catch (\Throwable $e) {
            report($e);
        }

        // Database sudah berhasil: sekarang aman menghapus file lama.
        $this->discard($trash);

        Log::info('admin.article.updated', [
            'admin_id' => auth()->id(),
            'article_id' => $this->article->id,
            'category_changed' => $this->categoryChanged,
            'ip' => request()->ip(),
        ]);

        session()->flash('status', 'Artikel diperbarui.');

        return Route::has('admin.articles.show')
            ? $this->redirectRoute('admin.articles.show', $this->article, navigate: true)
            : $this->redirectRoute('admin.articles.index', navigate: true);
    }

    // ---------- Internal ----------

    // Mengisi form dari isian tersimpan, hanya untuk key yang ada di definisi kategori saat ini.
    private function loadValues(): void
    {
        $this->customValues = [];
        $this->uploads = [];
        $this->clearFiles = [];

        foreach ($this->customDefs as $def) {
            $v = $this->storedValues[$def['key']] ?? null;

            if ($def['type'] !== 'file' && is_scalar($v)) {
                $this->customValues[$def['key']] = (string) $v;
            }
        }
    }

    // Hanya menghapus file di folder thumbnails/, resources/, dan media/ pada disk publik.
    // Menerima path ("thumbnails/x.jpg"), "/storage/thumbnails/x.jpg", atau URL penuh milik situs ini; URL luar diabaikan.
    private function discard(array $paths): void
    {
        $ownHosts = array_filter([
            parse_url((string) config('app.url'), PHP_URL_HOST),
            request()->getHost(),
        ]);

        foreach ($paths as $path) {
            if (blank($path) || ! is_string($path) || str_contains(urldecode($path), '..')) {
                continue;
            }

            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
                $host = parse_url($path, PHP_URL_HOST);

                if (! $host || ! in_array($host, $ownHosts, true)) {
                    continue;
                }

                $path = (string) parse_url($path, PHP_URL_PATH);
            }

            $path = preg_replace('#^/?storage/#', '', ltrim(rawurldecode($path), '/'));

            // File premium ada di disk privat (beserta pratinjaunya), bukan di disk publik.
            if (PremiumFiles::isPremiumPath($path)) {
                PremiumFiles::delete($path);

                continue;
            }

            if (str_starts_with($path, 'thumbnails/') || str_starts_with($path, 'resources/') || str_starts_with($path, 'media/')) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    // Pembatas laju: 30 simpan per menit per admin.
    private function allow(): bool
    {
        $key = 'admin-edit-article|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->dispatch('notify', message: 'Terlalu banyak percobaan. Coba lagi sebentar lagi.', type: 'error');

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
};
?>

@php
    $input = 'w-full px-4 py-2.5 border border-slate-200 rounded-lg bg-white focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b]';
    $label = 'block text-sm font-semibold text-[#33465c] mb-1';
    $selected = $this->categories->first(fn ($c) => (string) $c->id === $categoryId);

    // URL gambar yang aman: http(s) atau path lokal. Skema lain (javascript:, data:) ditolak.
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

        return str_starts_with($path, '/') ? $path : Storage::disk('public')->url($path);
    };

    $currentThumb = $thumb($article->thumbnail);
    $cancelUrl = Route::has('admin.articles.show') ? route('admin.articles.show', $article)
        : (Route::has('admin.articles.index') ? route('admin.articles.index') : '#');
@endphp

<div class="max-w-3xl space-y-6">
    <div>
        <a href="{{ $cancelUrl }}" wire:navigate class="text-sm font-semibold text-[#0a3768] hover:underline">&larr; Kembali</a>
        <h1 class="mt-2 font-serif text-2xl font-bold text-[#10243a]">Edit Artikel</h1>
        <p class="break-words text-sm text-slate-500">
            {{ $article->title }} · diperbarui {{ $article->updated_at?->diffForHumans() ?? '—' }}
        </p>
    </div>

    <form wire:submit="save" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6" novalidate>

        {{-- Kategori --}}
        <div>
            <label for="f-category" class="{{ $label }}">Kategori</label>
            <select id="f-category" wire:model.live="categoryId" class="{{ $input }}">
                <option value="">— Pilih kategori —</option>
                @foreach($this->categories as $c)
                    <option value="{{ $c->id }}">{{ $c->name }}</option>
                @endforeach
            </select>
            @error('categoryId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

            @if($this->categoryChanged)
                <p class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">
                    Kategori diganti. Isian field kategori lama (termasuk file yang pernah diunggah) akan dihapus saat disimpan; isi field kategori baru di bawah.
                </p>
            @endif
        </div>

        {{-- Judul & slug --}}
        <div>
            <label for="f-title" class="{{ $label }}">Judul</label>
            <input id="f-title" type="text" wire:model="title" maxlength="255" class="{{ $input }}">
            @error('title') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <div class="mb-1 flex items-center justify-between gap-3">
                <label for="f-slug" class="text-sm font-semibold text-[#33465c]">Slug</label>
                <button type="button" wire:click="regenerateSlug" class="text-xs font-semibold text-[#1474bd] hover:underline">Buat ulang dari judul</button>
            </div>
            <input id="f-slug" type="text" wire:model="slug" maxlength="255" class="{{ $input }} font-mono text-sm">
            <p class="mt-1 text-xs text-slate-400">Mengubah slug mengubah alamat artikel; link lama tidak akan berfungsi lagi.</p>
            @error('slug') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="f-excerpt" class="{{ $label }}">Ringkasan</label>
            <textarea id="f-excerpt" wire:model="excerpt" rows="3" maxlength="300" class="{{ $input }}"></textarea>
            @error('excerpt') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <span class="{{ $label }}">Isi artikel</span>
            {{-- wire:ignore: editor dikelola JavaScript, jangan di-morph Livewire --}}
            <div wire:ignore><x-rich-text-editor wire-model="content" /></div>
            @error('content') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        {{-- ===== Field tambahan kategori (definisi diatur di halaman Kategori) ===== --}}
        <div wire:loading.class="opacity-60" wire:target="categoryId">
            @if($selected)
                <section class="space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail {{ $selected->name }}</h2>

                    @if($this->customDefs === [])
                        <p class="rounded-lg border border-dashed border-slate-300 bg-white px-4 py-4 text-sm text-slate-500">
                            Kategori ini belum punya field tambahan. Tambahkan di
                            @if(Route::has('admin.categories.index'))
                                <a href="{{ route('admin.categories.index') }}" wire:navigate class="font-semibold text-[#1474bd] underline">halaman Kategori</a>
                            @else
                                halaman Kategori
                            @endif
                            kalau dibutuhkan.
                        </p>
                    @else
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach($this->customDefs as $def)
                                @php
                                    $isFile = $def['type'] === 'file';
                                    $model = ($isFile ? 'uploads.' : 'customValues.') . $def['key'];
                                @endphp
                                <div wire:key="cv-{{ $def['id'] }}" class="min-w-0 {{ in_array($def['type'], ['textarea', 'file'], true) ? 'sm:col-span-2' : '' }}">
                                    <label for="cv-{{ $def['id'] }}" class="{{ $label }}">
                                        {{ $def['label'] }}@if($def['required'])<span class="text-red-500" aria-hidden="true"> *</span>@endif
                                    </label>

                                    @switch($def['type'])
                                        @case('textarea')
                                            <textarea id="cv-{{ $def['id'] }}" wire:model="{{ $model }}" rows="4" maxlength="5000" class="{{ $input }}"></textarea>
                                            @break

                                        @case('number')
                                            <input id="cv-{{ $def['id'] }}" type="number" step="any" wire:model="{{ $model }}" class="{{ $input }}">
                                            @break

                                        @case('date')
                                            <input id="cv-{{ $def['id'] }}" type="date" wire:model="{{ $model }}" class="{{ $input }}">
                                            @break

                                        @case('url')
                                            <input id="cv-{{ $def['id'] }}" type="url" wire:model="{{ $model }}" maxlength="500" placeholder="https://" class="{{ $input }}">
                                            @break

                                        @case('select')
                                            @php
                                                $current = (string) ($customValues[$def['key']] ?? '');
                                            @endphp
                                            <select id="cv-{{ $def['id'] }}" wire:model="{{ $model }}" class="{{ $input }}">
                                                <option value="">— Pilih —</option>
                                                @foreach($def['options'] ?? [] as $option)
                                                    <option value="{{ $option }}">{{ $option }}</option>
                                                @endforeach
                                                {{-- Nilai lama yang sudah tidak ada di daftar pilihan tetap ditampilkan supaya tidak hilang diam-diam. --}}
                                                @if($current !== '' && ! in_array($current, $def['options'] ?? [], true))
                                                    <option value="{{ $current }}">{{ $current }} (pilihan lama)</option>
                                                @endif
                                            </select>
                                            @break

                                        @case('file')
                                            @if(! empty($this->existingFiles[$def['key']]) && empty($clearFiles[$def['key']]))
                                                @php
                                                    $currentPath = $this->existingFiles[$def['key']];
                                                    $isPdf = strtolower(pathinfo($currentPath, PATHINFO_EXTENSION)) === 'pdf';
                                                    $fileMissing = in_array($def['key'], $this->missingFiles, true);
                                                @endphp

                                                @if($fileMissing)
                                                    {{-- Tercatat di database, tetapi filenya tidak ada di penyimpanan. --}}
                                                    <p role="alert" class="mb-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-semibold text-red-700">
                                                        File tidak ditemukan di penyimpanan. Silakan unggah ulang file ini.
                                                        <span class="mt-1 block break-all font-mono text-xs font-normal text-red-600">{{ basename($currentPath) }}</span>
                                                    </p>
                                                @else
                                                    <p class="mb-2 rounded-lg bg-white px-3 py-2 text-sm text-slate-600">
                                                        File saat ini: <span class="break-all font-mono">{{ basename($currentPath) }}</span>
                                                        <span class="block text-xs text-slate-400">Pilih file baru hanya kalau ingin menggantinya.</span>
                                                        @unless($isPdf)
                                                            {{-- Isi file hanya bisa dilihat untuk PDF; Word, Excel, PowerPoint, dan ZIP tidak ditampilkan browser. --}}
                                                            <span class="mt-1 block text-xs text-slate-400">Isi file ini tidak bisa dilihat di browser (hanya PDF).</span>
                                                        @endunless
                                                    </p>

                                                    @if($isPdf && Route::has('admin.articles.file'))
                                                        <livewire:pdf-preview :article-id="$article->id" :file-key="$def['key']" mode="admin" :frame-title="'Isi PDF: ' . $def['label']" :key="'pdf-' . $def['key'] . '-' . md5((string) $currentPath)" />
                                                    @endif
                                                @endif
                                                @unless($def['required'])
                                                    <label class="mb-2 flex items-center gap-2 text-sm text-slate-600">
                                                        <input type="checkbox" wire:model.live="clearFiles.{{ $def['key'] }}" class="size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                                                        Hapus file ini
                                                    </label>
                                                @endunless
                                            @endif

                                            <input id="cv-{{ $def['id'] }}" type="file" wire:model="{{ $model }}" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip" class="block w-full text-sm">
                                            <div wire:loading wire:target="{{ $model }}" class="mt-1 text-xs text-slate-500">Mengunggah...</div>
                                            @if(! empty($uploads[$def['key']]))
                                                <p class="mt-1 text-sm text-slate-600">{{ $uploads[$def['key']]->getClientOriginalName() }} ({{ number_format($uploads[$def['key']]->getSize() / 1024, 0) }} KB)</p>
                                            @endif
                                            <p class="mt-1 text-xs text-slate-500">PDF, Word, Excel, PowerPoint, atau ZIP. Maksimal 10 MB.</p>
                                            @break

                                        @default
                                            <input id="cv-{{ $def['id'] }}" type="text" wire:model="{{ $model }}" maxlength="255" class="{{ $input }}">
                                    @endswitch

                                    @if($def['help']) <p class="mt-1 text-xs text-slate-500">{{ $def['help'] }}</p> @endif
                                    @error($model) <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif
        </div>

        {{-- ===== Thumbnail & status ===== --}}
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="f-thumb" class="{{ $label }}">Thumbnail</label>

                @if($thumbnail && $thumbnail->isPreviewable())
                    <img src="{{ $thumbnail->temporaryUrl() }}" alt="Pratinjau thumbnail baru" class="mb-3 aspect-[3/2] w-full rounded-lg object-cover">
                @elseif($currentThumb && ! $removeThumbnail)
                    <img src="{{ $currentThumb }}" alt="Thumbnail saat ini" referrerpolicy="no-referrer" class="mb-3 aspect-[3/2] w-full rounded-lg object-cover">
                @else
                    <div class="mb-3 flex aspect-[3/2] w-full items-center justify-center rounded-lg bg-slate-100 text-xs text-slate-400">Tanpa thumbnail</div>
                @endif

                <input id="f-thumb" type="file" wire:model="thumbnail" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm">
                <div wire:loading wire:target="thumbnail" class="mt-1 text-xs text-slate-500">Mengunggah...</div>
                @error('thumbnail') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

                @if($currentThumb && ! $thumbnail)
                    <label class="mt-2 flex items-center gap-2 text-sm text-slate-600">
                        <input type="checkbox" wire:model.live="removeThumbnail" class="size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                        Hapus thumbnail
                    </label>
                @endif
            </div>

            <div class="space-y-4">
                <div>
                    <label for="f-status" class="{{ $label }}">Status</label>
                    <select id="f-status" wire:model.live="status" class="{{ $input }}">
                        <option value="draft">Draft</option>
                        <option value="published">Published</option>
                        <option value="archived">Archived</option>
                    </select>
                    @error('status') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                @if($status === 'published')
                    <label class="flex items-center gap-2 text-sm font-semibold text-slate-700">
                        <input type="checkbox" wire:model="featured" class="size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                        <span><span class="text-[#d7a72b]" aria-hidden="true">★</span> Jadikan artikel unggulan</span>
                    </label>
                @endif
            </div>
        </div>

        <div class="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center">
            <a href="{{ $cancelUrl }}" wire:navigate class="rounded-lg border border-slate-200 px-5 py-2.5 text-center text-sm font-semibold text-slate-600 hover:bg-slate-50 sm:border-0 sm:px-2 sm:hover:bg-transparent sm:hover:underline">Batal</a>
            <button type="submit" wire:loading.attr="disabled" wire:target="save,thumbnail,uploads,editorImages"
                class="rounded-lg bg-[#0a3768] px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-[#06254a] disabled:opacity-60 sm:ml-auto">
                <span wire:loading.remove wire:target="save">Simpan Perubahan</span>
                <span wire:loading wire:target="save">Menyimpan...</span>
            </button>
        </div>
    </form>
</div>