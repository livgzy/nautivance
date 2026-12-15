<?php

use App\Models\Article;
use App\Models\Category;
use App\Support\CategoryFieldSchema;
use App\Support\EditorImages;
use App\Support\HtmlCleaner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts::admin')] #[Title('Dashboard Admin — Tambah Artikel')] class extends Component
{
    use WithFileUploads;

    // --- umum ---
    public ?int $categoryId = null;
    public string $title = '';
    public string $slug = '';
    public string $excerpt = '';
    public string $content = '';
    public bool $slugTouched = false;
    public bool $featured = false;
    public $thumbnail = null;

    // --- field tambahan kategori ---
    // Nama, jenis, dan wajib/tidaknya tiap field diatur di halaman Kategori; di sini hanya mengisi nilainya.
    public array $customValues = []; // customValues[key] = isi
    public array $uploads = [];      // uploads[key] = file untuk field berjenis file
    public array $editorImages = []; // editorImages[id] = gambar dari editor, ditahan sampai artikel disimpan

    // Dicek di SETIAP request Livewire (termasuk upload & update field).
    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    #[Computed]
    public function categories()
    {
        return Category::orderBy('name')->get();
    }

    // Field milik kategori terpilih, dibaca dari database (bukan dari input browser).
    #[Computed]
    public function customDefs(): array
    {
        if (! $this->categoryId) {
            return [];
        }

        $category = $this->categories->firstWhere('id', $this->categoryId);

        return $category ? CategoryFieldSchema::for($category) : [];
    }

    public function updatedTitle(): void
    {
        if (! $this->slugTouched) {
            $this->slug = Str::slug($this->title);
        }
    }

    public function updatedSlug(): void
    {
        $this->slugTouched = true;
    }

    public function updatedCategoryId(): void
    {
        // Ganti kategori = isian kategori lama dibuang supaya tidak ikut tersimpan/ter-validasi.
        $this->resetValidation();
        $this->customValues = [];
        $this->uploads = [];
        unset($this->customDefs);
    }

    // Validasi file begitu dipilih; kalau gagal, file dibuang (tidak sempat dipreview).
    public function updatedThumbnail(): void
    {
        try {
            $this->validateOnly('thumbnail', ['thumbnail' => $this->thumbnailRules()]);
        } catch (ValidationException $e) {
            $this->reset('thumbnail');
            throw $e;
        }
    }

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

    // $key = key field. Hanya field berjenis file milik kategori terpilih yang diterima.
    public function updatedUploads($value, $key): void
    {
        $key = (string) $key;
        $rules = CategoryFieldSchema::fileRules($this->customDefs);

        if (! isset($rules["uploads.$key"])) {
            unset($this->uploads[$key]);

            return;
        }

        try {
            $this->validateOnly("uploads.$key", ["uploads.$key" => ['nullable', ...array_slice($rules["uploads.$key"], 1)]], $this->messages(), $this->fieldLabels());
        } catch (ValidationException $e) {
            unset($this->uploads[$key]);

            throw $e;
        }
    }

    private function thumbnailRules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'];
    }

    protected function rules(): array
    {
        return [
            'categoryId' => ['required', 'integer', Rule::exists('categories', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('articles', 'slug')],
            'excerpt' => ['required', 'string', 'max:300'],
            'content' => ['required', 'string', 'max:200000'],
            'thumbnail' => $this->thumbnailRules(),
        ]
            + CategoryFieldSchema::rules($this->customDefs)
            + CategoryFieldSchema::fileRules($this->customDefs);
    }

    protected function messages(): array
    {
        return [
            'slug.regex' => 'Slug hanya boleh huruf kecil, angka, dan tanda hubung.',
            'slug.unique' => 'Slug sudah dipakai artikel lain.',
        ] + CategoryFieldSchema::messages();
    }

    private function fieldLabels(): array
    {
        return CategoryFieldSchema::labels($this->customDefs);
    }

    // $status dari tombol: hanya 'draft' atau 'published' yang diterima.
    public function save(string $status): void
    {
        abort_unless(in_array($status, ['draft', 'published'], true), 422);

        $key = 'admin-article-mutate|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 20)) {
            $this->addError('title', 'Terlalu banyak aksi. Coba lagi sebentar lagi.');

            return;
        }

        RateLimiter::hit($key, 60);

        $this->title = trim($this->title);
        $this->slug = Str::lower(trim($this->slug));

        $this->validate($this->rules(), $this->messages(), $this->fieldLabels());

        // Unggulan hanya berlaku untuk artikel yang langsung diterbitkan.
        $makeFeatured = $this->featured && $status === 'published';

        // Gambar baru di editor masih berupa alamat sementara (blob:). Ganti dengan alamat permanen sekarang;
        // filenya baru ditulis ke storage di dalam transaksi di bawah.
        [$html, $imagePlan, $imagesMissing] = EditorImages::resolve($this->content, $this->editorImages);

        if ($imagesMissing) {
            $this->addError('content', 'Ada gambar yang belum selesai diunggah atau tidak valid. Tunggu sebentar, atau hapus gambar itu lalu sisipkan lagi.');

            return;
        }

        // Bersihkan HTML di server; apa pun yang dikirim browser tidak dipercaya.
        $content = HtmlCleaner::clean($html);

        if (trim(strip_tags($content, '<img>')) === '') {
            $this->addError('content', 'Isi artikel tidak boleh kosong.');

            return;
        }

        $defs = $this->customDefs;

        // Hanya key yang ada di definisi kategori yang disimpan; key lain dari browser diabaikan.
        $custom = CategoryFieldSchema::clean($defs, $this->customValues);

        $category = Category::findOrFail($this->categoryId);
        $stored = []; // file yang sudah ditulis ke disk, dihapus lagi kalau transaksi gagal

        try {
            $article = DB::transaction(function () use ($status, $content, $custom, $defs, $makeFeatured, $imagePlan, &$stored) {
                EditorImages::store($imagePlan, $stored);

                $thumbUrl = null;
                if ($this->thumbnail) {
                    $path = $this->thumbnail->store('thumbnails', 'public');
                    $stored[] = $path;
                    $thumbUrl = Storage::disk('public')->url($path);
                }

                // Field berjenis file: nilainya path file yang baru disimpan.
                foreach (CategoryFieldSchema::fileKeys($defs) as $fileKey) {
                    if (! empty($this->uploads[$fileKey])) {
                        $path = $this->uploads[$fileKey]->store('resources', 'public');
                        $stored[] = $path;
                        $custom[$fileKey] = $path;
                    }
                }

                $article = Article::create([
                    'category_id' => $this->categoryId,
                    'user_id' => auth()->id(),
                    'title' => $this->title,
                    'slug' => $this->slug,
                    'excerpt' => trim($this->excerpt),
                    'content' => $content,
                    'thumbnail' => $thumbUrl,
                    'status' => $status,
                    // Tanggal terbit otomatis: waktu saat artikel diterbitkan. Draft belum punya tanggal terbit.
                    'published_at' => $status === 'published' ? now() : null,
                ]);

                if ($makeFeatured) {
                    $article->is_featured = true;
                    $article->featured_order = (int) Article::where('is_featured', true)->max('featured_order') + 1;
                    $article->save();
                }

                // Nilai field tambahan (termasuk path file) disimpan di kolom JSON articles.field_values.
                $article->forceFill(['field_values' => CategoryFieldSchema::toStorage($article, $custom)])->save();

                return $article;
            });
        } catch (UniqueConstraintViolationException) {
            Storage::disk('public')->delete($stored);
            $this->addError('slug', 'Slug sudah dipakai artikel lain. Ganti lalu simpan lagi.');

            return;
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($stored);
            report($e);
            $this->addError('title', 'Artikel gagal disimpan. Coba lagi; kalau terus terjadi, cek log server.');

            return;
        }

        Log::info('admin.article.created', [
            'admin_id' => auth()->id(),
            'article_id' => $article->id,
            'category' => $category->slug,
            'status' => $status,
            'ip' => request()->ip(),
        ]);

        session()->flash('status', "Artikel '{$article->title}' disimpan sebagai {$status}.");

        $this->redirectRoute('admin.articles.index', navigate: true);
    }
};
?>

@php
    $input = 'w-full px-4 py-2.5 border rounded-lg bg-white focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b]';
    $label = 'block text-sm font-semibold text-[#33465c] mb-1';
    $selected = $this->categories->firstWhere('id', $categoryId);
@endphp

<div class="space-y-6">
    <div>
        <a href="{{ route('admin.articles.index') }}" wire:navigate class="text-sm font-semibold text-[#1474bd] hover:underline">&larr; Kembali ke daftar artikel</a>
        <h1 class="mt-2 font-serif text-2xl font-bold text-[#10243a]">Tambah Artikel</h1>
    </div>

    <form wire:submit.prevent novalidate class="grid gap-6 lg:grid-cols-[1fr_320px]">

        {{-- ===== KOLOM UTAMA ===== --}}
        <div class="space-y-6 min-w-0">
            <div class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                <div>
                    <label for="title" class="{{ $label }}">Judul</label>
                    <input id="title" type="text" wire:model.live.debounce.300ms="title" maxlength="255" autocomplete="off"
                        class="{{ $input }} @error('title') border-red-400 @else border-slate-200 @enderror">
                    @error('title') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="slug" class="{{ $label }}">Slug (bagian URL)</label>
                    <input id="slug" type="text" wire:model.live.debounce.300ms="slug" maxlength="255" autocomplete="off"
                        class="{{ $input }} font-mono text-sm @error('slug') border-red-400 @else border-slate-200 @enderror">
                    @error('slug') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="excerpt" class="{{ $label }}">Ringkasan <span class="font-normal text-slate-400">(maks. 300 karakter)</span></label>
                    <textarea id="excerpt" wire:model="excerpt" rows="3" maxlength="300"
                        class="{{ $input }} @error('excerpt') border-red-400 @else border-slate-200 @enderror"></textarea>
                    @error('excerpt') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <span class="{{ $label }}">Isi artikel</span>
                    {{-- wire:ignore: Quill dikelola JavaScript, jangan di-morph Livewire --}}
                    <div wire:ignore class="rounded-lg border border-slate-200 overflow-hidden">
                        <x-rich-text-editor wire-model="content" />
                    </div>
                    @error('content') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            {{-- ===== FIELD TAMBAHAN KATEGORI (definisi diatur di halaman Kategori) ===== --}}
            <div wire:loading.class="opacity-60" wire:target="categoryId">
                @if($selected)
                    <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                        <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail {{ $selected->name }}</h2>

                        @if($this->customDefs === [])
                            <p class="rounded-lg border border-dashed border-slate-300 px-4 py-4 text-sm text-slate-500">
                                Kategori ini belum punya field tambahan. Tambahkan di
                                <a href="{{ route('admin.categories.index') }}" wire:navigate class="font-semibold text-[#1474bd] underline">halaman Kategori</a>
                                kalau dibutuhkan.
                            </p>
                        @else
                            <div class="grid gap-5 sm:grid-cols-2">
                                @foreach($this->customDefs as $def)
                                    @php
                                        $isFile = $def['type'] === 'file';
                                        $model = ($isFile ? 'uploads.' : 'customValues.') . $def['key'];
                                    @endphp
                                    <div wire:key="cv-{{ $def['id'] }}" class="{{ in_array($def['type'], ['textarea', 'file'], true) ? 'sm:col-span-2' : '' }}">
                                        <label for="cv-{{ $def['id'] }}" class="{{ $label }}">
                                            {{ $def['label'] }}@if($def['required'])<span class="text-red-500" aria-hidden="true"> *</span>@endif
                                        </label>

                                        @switch($def['type'])
                                            @case('textarea')
                                                <textarea id="cv-{{ $def['id'] }}" wire:model="{{ $model }}" rows="4" maxlength="5000"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror"></textarea>
                                                @break

                                            @case('number')
                                                <input id="cv-{{ $def['id'] }}" type="number" step="any" wire:model="{{ $model }}"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror">
                                                @break

                                            @case('date')
                                                <input id="cv-{{ $def['id'] }}" type="date" wire:model="{{ $model }}"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror">
                                                @break

                                            @case('url')
                                                <input id="cv-{{ $def['id'] }}" type="url" wire:model="{{ $model }}" maxlength="500" placeholder="https://"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror">
                                                @break

                                            @case('select')
                                                <select id="cv-{{ $def['id'] }}" wire:model="{{ $model }}"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror">
                                                    <option value="">— Pilih —</option>
                                                    @foreach($def['options'] ?? [] as $option)
                                                        <option value="{{ $option }}">{{ $option }}</option>
                                                    @endforeach
                                                </select>
                                                @break

                                            @case('file')
                                                <input id="cv-{{ $def['id'] }}" type="file" wire:model="{{ $model }}" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip"
                                                    class="block w-full text-sm file:mr-4 file:rounded-lg file:border-0 file:bg-[#0a3768] file:px-4 file:py-2 file:font-semibold file:text-white hover:file:bg-[#06254a]">
                                                <div wire:loading wire:target="{{ $model }}" class="mt-1 text-sm text-slate-500">Mengunggah...</div>
                                                @if(! empty($uploads[$def['key']]))
                                                    <p class="mt-1 text-sm text-slate-600">{{ $uploads[$def['key']]->getClientOriginalName() }} ({{ number_format($uploads[$def['key']]->getSize() / 1024, 0) }} KB)</p>
                                                @endif
                                                <p class="mt-1 text-xs text-slate-500">PDF, Word, Excel, PowerPoint, atau ZIP. Maksimal 10 MB.</p>
                                                @break

                                            @default
                                                <input id="cv-{{ $def['id'] }}" type="text" wire:model="{{ $model }}" maxlength="255"
                                                    class="{{ $input }} @error($model) border-red-400 @else border-slate-200 @enderror">
                                        @endswitch

                                        @if($def['help']) <p class="mt-1 text-xs text-slate-500">{{ $def['help'] }}</p> @endif
                                        @error($model) <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif
            </div>
        </div>

        {{-- ===== SIDEBAR ===== --}}
        <aside class="space-y-6">
            <div class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                <div>
                    <label for="categoryId" class="{{ $label }}">Kategori</label>
                    <select id="categoryId" wire:model.live="categoryId" class="{{ $input }} @error('categoryId') border-red-400 @else border-slate-200 @enderror">
                        <option value="">— Pilih kategori —</option>
                        @foreach($this->categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                    @error('categoryId') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    @if($this->categories->isEmpty())
                        <p class="mt-1 text-xs text-amber-700">Belum ada kategori. <a class="underline" href="{{ route('admin.categories.index') }}" wire:navigate>Buat dulu</a>.</p>
                    @endif
                </div>

                <div>
                    <span class="{{ $label }}">Thumbnail</span>
                    <input type="file" wire:model="thumbnail" accept="image/jpeg,image/png,image/webp"
                        class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:font-semibold hover:file:bg-slate-200">
                    <div wire:loading wire:target="thumbnail" class="mt-2 text-sm text-slate-500">Mengunggah...</div>
                    @if($thumbnail)
                        <img src="{{ $thumbnail->temporaryUrl() }}" alt="Pratinjau thumbnail" class="mt-3 aspect-[3/2] w-full rounded-lg object-cover">
                    @endif
                    <p class="mt-1 text-xs text-slate-500">JPG, PNG, atau WebP. Maksimal 2 MB.</p>
                    @error('thumbnail') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="flex cursor-pointer items-start gap-2 text-sm">
                        <input type="checkbox" wire:model="featured" class="mt-0.5 size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                        <span>
                            <span class="font-semibold text-[#33465c]">Tampilkan sebagai unggulan</span>
                            <span class="block text-xs text-slate-500">Muncul di home. Hanya berlaku saat menekan <strong>Terbitkan</strong>, bukan draft.</span>
                        </span>
                    </label>
                </div>

                <div class="flex flex-col gap-2 pt-1">
                    <button type="button" wire:click="save('published')" wire:loading.attr="disabled" wire:target="save,thumbnail,uploads,editorImages"
                        class="rounded-lg bg-[#0a3768] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#06254a] transition disabled:opacity-60">
                        <span wire:loading.remove wire:target="save">Terbitkan</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </button>
                    <button type="button" wire:click="save('draft')" wire:loading.attr="disabled" wire:target="save,thumbnail,uploads,editorImages"
                        class="rounded-lg border border-slate-300 px-5 py-2.5 text-sm font-semibold text-[#10243a] hover:bg-slate-50 transition disabled:opacity-60">
                        Simpan sebagai draft
                    </button>
                </div>
            </div>
        </aside>
    </form>
</div>