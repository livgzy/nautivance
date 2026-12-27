<?php

use App\Models\Article;
use App\Models\ArticleProduct;
use App\Models\Category;
use App\Support\CategoryFieldSchema;
use App\Support\Midtrans;
use App\Support\PdfPreview;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Layout('layouts::admin')] #[Title('Harga file')] class extends Component
{
    use WithPagination, WithFileUploads;

    public const MIN_PRICE = 1000;
    public const MAX_PRICE = 50000000;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    // Artikel yang sedang diatur. Locked: tidak bisa diganti dari browser.
    #[Locked]
    public ?int $articleId = null;

    public string $price = '';
    // Halaman PDF yang boleh dilihat gratis, contoh "1-3,5".
    public string $previewRange = '1-3';

    // File yang dipilih untuk mengganti file artikel: uploads[key field] = file.
    public array $uploads = [];

    // Laporan terakhir dari PremiumFiles::sync() untuk ditampilkan ke admin.
    #[Locked]
    public array $report = [];

    public string $flash = '';
    public string $flashType = 'success';

    public function boot(): void
    {
        $this->authorizeAdmin();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    // ID kategori yang punya minimal satu field berjenis file (hanya artikel di kategori ini yang bisa dijual).
    #[Computed]
    public function sellableCategoryIds(): array
    {
        return Category::query()->get(['id', 'field_schema'])
            ->filter(fn ($c) => CategoryFieldSchema::fileKeys(CategoryFieldSchema::for($c)) !== [])
            ->pluck('id')
            ->all();
    }

    #[Computed]
    public function articles()
    {
        $term = trim($this->search);

        return Article::query()
            ->select(['id', 'category_id', 'title', 'status'])
            ->with('category:id,name')
            ->whereIn('category_id', $this->sellableCategoryIds)
            ->when($term !== '', fn ($q) => $q->where('title', 'like', '%' . addcslashes($term, '\\%_') . '%'))
            ->latest('id')
            ->paginate(10);
    }

    #[Computed]
    public function products(): array
    {
        $ids = $this->articles->pluck('id')->all();

        return ArticleProduct::whereIn('article_id', $ids)->get()->keyBy('article_id')->all();
    }

    #[Computed]
    public function selected(): ?Article
    {
        return $this->articleId
            ? Article::select(['id', 'category_id', 'title', 'slug', 'status'])->with('category:id,name')->find($this->articleId)
            : null;
    }

    #[Computed]
    public function selectedProduct(): ?ArticleProduct
    {
        return $this->articleId ? ArticleProduct::where('article_id', $this->articleId)->first() : null;
    }

    // Definisi semua field kategori milik artikel yang sedang diatur (dibaca dari database).
    private function defs(): array
    {
        if (! $this->articleId) {
            return [];
        }

        $categoryId = Article::whereKey($this->articleId)->value('category_id');
        $category = $categoryId ? Category::find($categoryId) : null;

        return $category ? CategoryFieldSchema::for($category) : [];
    }

    // Field berjenis file milik artikel terpilih, beserta kondisi file saat ini.
    #[Computed]
    public function fileFields(): array
    {
        $current = collect(PremiumFiles::files((int) $this->articleId))->keyBy('key');

        return collect($this->defs())
            ->filter(fn ($d) => ($d['type'] ?? '') === 'file')
            ->map(fn ($d) => [
                'key' => $d['key'],
                'label' => $d['label'],
                'required' => (bool) ($d['required'] ?? false),
                'current' => $current->get($d['key']),
            ])
            ->values()
            ->all();
    }

    // File PDF artikel terpilih yang ada di penyimpanan (berbayar maupun gratis), untuk pratinjau di bawah daftar.
    #[Computed]
    public function pdfFiles(): array
    {
        return collect($this->fileFields)
            ->filter(fn ($f) => $f['current'] && ! $f['current']['missing'] && $f['current']['ext'] === 'pdf')
            ->values()
            ->all();
    }

    // Validasi file begitu dipilih; kalau gagal, file dibuang.
    public function updatedUploads($value, $key): void
    {
        $this->authorizeAdmin();

        $key = (string) $key;
        $defs = $this->defs();
        $rules = CategoryFieldSchema::fileRules($defs);

        if (! isset($rules["uploads.$key"])) {
            unset($this->uploads[$key]);

            return;
        }

        try {
            $this->validateOnly("uploads.$key", ["uploads.$key" => ['nullable', ...array_slice($rules["uploads.$key"], 1)]], CategoryFieldSchema::messages(), CategoryFieldSchema::labels($defs));
        } catch (ValidationException $e) {
            unset($this->uploads[$key]);

            throw $e;
        }
    }

    // Ganti atau isi file sebuah field langsung dari sini, tanpa membuka halaman Edit artikel.
    public function replaceFile(string $key): void
    {
        if (! $this->allowMutation() || ! $this->articleId) {
            return;
        }

        $defs = $this->defs();
        $rules = CategoryFieldSchema::fileRules($defs);

        if (! isset($rules["uploads.$key"])) {
            $this->notify('Field file tidak ditemukan.', 'error');

            return;
        }

        if (empty($this->uploads[$key])) {
            $this->addError("uploads.$key", 'Pilih file dulu.');

            return;
        }

        $this->validate(["uploads.$key" => ['required', ...array_slice($rules["uploads.$key"], 1)]], CategoryFieldSchema::messages(), CategoryFieldSchema::labels($defs));

        try {
            $row = PremiumFiles::replace($this->articleId, $key, $this->uploads[$key]);
        } catch (\Throwable $e) {
            report($e);
            $this->notify('File gagal diganti. Lihat log server.', 'error');

            return;
        }

        unset($this->uploads[$key]);
        $this->resetValidation();
        $this->report = [$row];

        Log::info('admin.product.file_replaced', ['admin_id' => auth()->id(), 'article_id' => $this->articleId, 'field' => $key]);

        $this->refreshData();
        $this->notify($row['preview'] === 'failed' ? 'File diganti, tetapi pratinjau belum dibuat. Lihat hasilnya di bawah.' : 'File diganti.', $row['preview'] === 'failed' ? 'error' : 'success');
    }

    public function select(int $id): void
    {
        $this->authorizeAdmin();

        $article = Article::find($id, ['id', 'category_id']);

        if (! $article || ! in_array((int) $article->category_id, array_map('intval', $this->sellableCategoryIds), true)) {
            $this->notify('Artikel ini tidak punya field file, jadi tidak bisa dijual.', 'error');

            return;
        }

        $product = ArticleProduct::where('article_id', $id)->first();

        $this->articleId = $id;
        $this->price = $product ? (string) $product->price : '';
        $this->previewRange = $product ? (string) $product->preview_range : '1-3';
        $this->report = [];
        $this->uploads = [];
        $this->flash = '';
        $this->resetValidation();
        unset($this->selected, $this->selectedProduct, $this->fileFields, $this->pdfFiles);
    }

    public function close(): void
    {
        $this->articleId = null;
        $this->report = [];
        $this->uploads = [];
        $this->resetValidation();
        unset($this->selected, $this->selectedProduct, $this->fileFields, $this->pdfFiles);
    }

    public function save(): void
    {
        if (! $this->allowMutation() || ! $this->articleId) {
            return;
        }

        $this->price = preg_replace('/\D+/', '', $this->price) ?? '';

        $this->validate([
            'price' => ['required', 'integer', 'min:' . self::MIN_PRICE, 'max:' . self::MAX_PRICE],
            'previewRange' => ['required', 'string', 'max:100', function ($attribute, $value, $fail) {
                if (PdfPreview::numbers((string) $value) === null) {
                    $fail('Tulis nomor halaman seperti 1-3 atau 1-3,5 (angka mulai dari 1, urut naik).');
                }
            }],
        ], [
            'previewRange.required' => 'Halaman pratinjau wajib diisi.',
            'price.required' => 'Harga wajib diisi.',
            'price.min' => 'Harga minimal Rp ' . number_format(self::MIN_PRICE, 0, ',', '.') . '.',
            'price.max' => 'Harga maksimal Rp ' . number_format(self::MAX_PRICE, 0, ',', '.') . '.',
        ], ['previewRange' => 'halaman pratinjau']);

        $this->previewRange = PdfPreview::normalize($this->previewRange) ?? '1';

        $article = Article::find($this->articleId, ['id', 'category_id']);

        if (! $article || ! in_array((int) $article->category_id, array_map('intval', $this->sellableCategoryIds), true)) {
            $this->notify('Artikel tidak bisa dijual.', 'error');

            return;
        }

        ArticleProduct::updateOrCreate(
            ['article_id' => $article->id],
            ['price' => (int) $this->price, 'preview_range' => $this->previewRange],
        );

        // Pindahkan file ke penyimpanan privat dan buat pratinjau. Ulang pratinjau supaya jumlah halaman terbaru dipakai.
        try {
            $this->report = PremiumFiles::sync($article->id, true);
        } catch (\Throwable $e) {
            report($e);
            $this->notify('Harga tersimpan, tetapi file gagal dipindahkan. Lihat log server.', 'error');

            return;
        }

        Log::info('admin.product.saved', ['admin_id' => auth()->id(), 'article_id' => $article->id, 'price' => (int) $this->price]);

        $this->refreshData();
        $this->notify('Harga disimpan.');
    }

    public function makeFree(): void
    {
        if (! $this->allowMutation() || ! $this->articleId) {
            return;
        }

        ArticleProduct::where('article_id', $this->articleId)->delete();

        try {
            $this->report = PremiumFiles::sync($this->articleId, true);
        } catch (\Throwable $e) {
            report($e);
            $this->notify('Harga dihapus, tetapi file gagal dibuka kembali. Lihat log server.', 'error');

            return;
        }

        Log::info('admin.product.removed', ['admin_id' => auth()->id(), 'article_id' => $this->articleId]);

        $this->price = '';
        $this->refreshData();
        $this->notify('Artikel dijadikan gratis.');
    }

    private function refreshData(): void
    {
        unset($this->articles, $this->products, $this->selected, $this->selectedProduct, $this->fileFields, $this->pdfFiles);
    }

    private function notify(string $message, string $type = 'success'): void
    {
        $this->flash = $message;
        $this->flashType = $type;
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    // 30 aksi ubah data per menit per admin.
    private function allowMutation(): bool
    {
        $this->authorizeAdmin();

        $key = 'admin-product-mutate|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->notify('Terlalu banyak aksi. Coba lagi sebentar lagi.', 'error');

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    public function render()
    {
        // ['midtransReady' => Midtrans::configured()]
        return $this->view();
    }
};
?>

<div class="space-y-6">
    <div>
        <h1 class="font-serif text-2xl font-bold text-[#10243a]">Harga file</h1>
        <p class="mt-1 text-sm text-slate-500">Atur artikel mana yang file-nya berbayar. Pengunjung bisa melihat pratinjau beberapa halaman, lalu membayar sekali untuk file lengkap. Hanya artikel di kategori yang punya field berjenis file yang muncul di sini.</p>
    </div>

    {{-- @unless($midtransReady)
        <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">MIDTRANS_SERVER_KEY belum diisi di .env, jadi tombol Beli belum bisa dipakai pengunjung. Harga tetap bisa diatur.</div>
    @endunless --}}

    @if($flash !== '')
        <div role="status" @class([
            'rounded-lg border px-4 py-3 text-sm',
            'border-emerald-200 bg-emerald-50 text-emerald-700' => $flashType === 'success',
            'border-red-200 bg-red-50 text-red-700' => $flashType !== 'success',
        ])>{{ $flash }}</div>
    @endif

    <div class="grid gap-6 lg:grid-cols-5">
        {{-- Daftar artikel --}}
        <section class="space-y-4 lg:col-span-3">
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="Cari judul artikel..." aria-label="Cari judul artikel"
                   class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20">

            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                @forelse($this->articles as $a)
                    @php($p = $this->products[$a->id] ?? null)
                    <div wire:key="prod-{{ $a->id }}" @class(['flex items-center gap-3 border-b border-slate-100 px-4 py-3 last:border-b-0', 'bg-slate-50' => $articleId === $a->id])>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-[#10243a]">{{ $a->title }}</p>
                            <p class="text-xs text-slate-400">{{ $a->category?->name }} &middot; {{ $a->status }}</p>
                        </div>
                        @if($p)
                            <span class="shrink-0 rounded-full bg-[#d7a72b]/20 px-2.5 py-1 text-xs font-bold text-[#7a5a00]">{{ \App\Models\ArticleProduct::rupiah($p->price) }}</span>
                        @else
                            <span class="shrink-0 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-500">Gratis</span>
                        @endif
                        <button type="button" wire:click="select({{ $a->id }})" class="shrink-0 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-[#1474bd] hover:bg-white">Atur</button>
                    </div>
                @empty
                    <p class="px-4 py-10 text-center text-sm text-slate-400">Belum ada artikel di kategori yang punya field file.</p>
                @endforelse
            </div>

            {{ $this->articles->links() }}

            {{-- Pratinjau isi PDF artikel yang sedang diatur, baik file berbayar (terkunci) maupun gratis. Word, Excel, dll tidak bisa. --}}
            @if($this->selected && $this->pdfFiles !== [])
                <div class="min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
                    <div class="min-w-0">
                        <h2 class="font-serif text-lg font-bold text-[#10243a]">Pratinjau isi file</h2>
                        <p class="break-words text-sm text-slate-500">{{ $this->selected->title }}</p>
                    </div>

                    @foreach($this->pdfFiles as $pf)
                        <div wire:key="pv-{{ $pf['key'] }}" class="min-w-0">
                            <p class="text-sm font-semibold text-[#10243a]">{{ $pf['label'] }}</p>
                            <livewire:pdf-preview :article-id="$articleId" :file-key="$pf['key']" mode="admin" size="lg" :frame-title="'Isi PDF: ' . $pf['label']" :key="'pdf-' . $pf['key'] . '-' . $pf['current']['version']" />
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Form harga --}}
        <section class="lg:col-span-2">
            @if($this->selected)
                <div class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Atur harga</h2>
                            <p class="mt-1 break-words text-sm text-slate-500">{{ $this->selected->title }}</p>
                        </div>
                        <button type="button" wire:click="close" aria-label="Tutup" class="rounded-lg px-2 py-1 text-slate-400 hover:bg-slate-100">&times;</button>
                    </div>

                    @if($this->selected->status !== 'published')
                        <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">Artikel ini belum terbit, jadi belum terlihat oleh pengunjung.</p>
                    @endif

                    <form wire:submit="save" class="space-y-4">
                        <div>
                            <label for="pr-price" class="mb-1 block text-sm font-semibold text-slate-700">Harga (Rupiah)</label>
                            <div class="flex items-center gap-2">
                                <span class="text-sm text-slate-500">Rp</span>
                                <input id="pr-price" type="text" inputmode="numeric" wire:model="price" placeholder="25000"
                                       class="w-full rounded-lg border px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 @error('price') border-red-400 @else border-slate-200 @enderror">
                            </div>
                            @error('price') <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="pr-pages" class="mb-1 block text-sm font-semibold text-slate-700">Halaman pratinjau gratis (PDF)</label>
                            <input id="pr-pages" type="text" wire:model="previewRange" maxlength="100" placeholder="1-3,5" autocomplete="off"
                                   class="w-full rounded-lg border px-3 py-2 font-mono text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 sm:w-64 @error('previewRange') border-red-400 @else border-slate-200 @enderror">
                            @error('previewRange') <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-slate-400">Pilih halaman yang boleh dilihat gratis, contoh <code class="font-mono">1-3,5</code> artinya halaman 1, 2, 3, dan 5. Pratinjau tidak boleh memuat semua halaman. Hanya file PDF yang bisa dipratinjau, file lain tetap terkunci tanpa pratinjau.</p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <button type="submit" wire:loading.attr="disabled" wire:target="save,makeFree" class="rounded-lg bg-[#06254a] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#0a3768] disabled:opacity-50">
                                <span wire:loading.remove wire:target="save">Simpan harga</span>
                                <span wire:loading wire:target="save">Memproses file...</span>
                            </button>

                            @if($this->selectedProduct)
                                <button type="button" wire:click="makeFree" wire:confirm="Jadikan artikel ini gratis? File akan dibuka kembali untuk umum." wire:loading.attr="disabled" wire:target="save,makeFree"
                                        class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-50">Jadikan gratis</button>
                            @endif
                        </div>
                    </form>

                    {{-- Ganti / unggah file langsung dari sini --}}
                    @if($this->fileFields !== [])
                        <div class="space-y-3 border-t border-slate-100 pt-4">
                            <p class="text-sm font-semibold text-slate-700">File artikel</p>

                            @foreach($this->fileFields as $f)
                                @php($ek = 'uploads.' . $f['key'])
                                <div wire:key="ff-{{ $f['key'] }}" class="min-w-0 space-y-2 rounded-lg border border-slate-200 p-3">
                                    <p class="text-sm font-semibold text-[#10243a]">{{ $f['label'] }}@if($f['required'])<span class="text-red-500" aria-hidden="true"> *</span>@endif</p>

                                    @if($f['current'] && $f['current']['missing'])
                                        <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">File tidak ditemukan di penyimpanan. Silakan unggah ulang file ini.</p>
                                    @else
                                        <p class="text-xs text-slate-500">
                                            @if($f['current'])
                                                Saat ini: file {{ strtoupper($f['current']['ext']) }}
                                                &middot; {{ $f['current']['premium'] ? 'terkunci' : 'terbuka untuk umum' }}
                                                @if($f['current']['premium'])
                                                    &middot; {{ $f['current']['has_preview'] ? 'ada pratinjau' : 'tanpa pratinjau' }}
                                                @endif
                                            @else
                                                Belum ada file.
                                            @endif
                                        </p>
                                    @endif

                                    <input type="file" wire:model="uploads.{{ $f['key'] }}" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip" aria-label="Pilih file untuk {{ $f['label'] }}"
                                           class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:font-semibold hover:file:bg-slate-200">
                                    <div wire:loading wire:target="uploads.{{ $f['key'] }}" class="text-xs text-slate-500">Mengunggah...</div>
                                    @if(! empty($uploads[$f['key']]))
                                        <p class="text-xs text-slate-600">{{ $uploads[$f['key']]->getClientOriginalName() }} ({{ number_format($uploads[$f['key']]->getSize() / 1024, 0) }} KB)</p>
                                    @endif
                                    @error($ek) <p role="alert" class="text-xs text-red-600">{{ $message }}</p> @enderror
                                    <p class="text-xs text-slate-400">PDF, Word, Excel, PowerPoint, atau ZIP. Maksimal 10 MB. File lama dihapus setelah file baru tersimpan.</p>

                                    <button type="button" wire:click="replaceFile('{{ $f['key'] }}')" wire:loading.attr="disabled" wire:target="replaceFile,uploads.{{ $f['key'] }}"
                                            class="rounded-lg bg-[#0a3768] px-4 py-2 text-xs font-semibold text-white hover:bg-[#06254a] disabled:opacity-50">
                                        <span wire:loading.remove wire:target="replaceFile">{{ $f['current'] ? ($f['current']['missing'] ? 'Unggah ulang file' : 'Ganti file') : 'Unggah file' }}</span>
                                        <span wire:loading wire:target="replaceFile">Memproses file...</span>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($report !== [])
                        <div class="space-y-2 border-t border-slate-100 pt-4">
                            <p class="text-sm font-semibold text-slate-700">Hasil pemrosesan file</p>
                            @foreach($report as $r)
                                <div wire:key="rep-{{ $r['key'] }}" @class([
                                    'rounded-lg border px-3 py-2 text-xs',
                                    'border-emerald-200 bg-emerald-50 text-emerald-800' => $r['preview'] === 'ok' || (! $r['locked'] && $r['preview'] === 'none'),
                                    'border-red-200 bg-red-50 text-red-700' => $r['preview'] === 'failed',
                                    'border-slate-200 bg-slate-50 text-slate-600' => $r['preview'] === 'none' && $r['locked'],
                                ])>
                                    <p class="font-semibold">{{ $r['label'] }} &middot; {{ $r['locked'] ? 'terkunci' : 'terbuka' }}@if($r['preview'] === 'ok' && $r['pages'] > 0) &middot; pratinjau {{ $r['pages'] }} dari {{ $r['total'] }} halaman @endif</p>
                                    <p>{{ $r['note'] }}</p>
                                    @if($r['preview'] === 'ok' && $r['pages'] > 0 && \Illuminate\Support\Facades\Route::has('premium.preview'))
                                        <a href="{{ route('premium.preview', [$this->selected->slug, $r['key']]) }}" target="_blank" rel="noopener" class="mt-1 inline-block font-semibold underline">Buka pratinjau</a>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @else
                <div class="rounded-2xl border border-dashed border-slate-300 px-5 py-10 text-center text-sm text-slate-400">Pilih artikel di daftar untuk mengatur harganya.</div>
            @endif
        </section>
    </div>
</div>