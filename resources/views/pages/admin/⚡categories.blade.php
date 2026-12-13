<?php

use App\Models\Category;
use App\Support\CategoryFieldSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::admin')] #[Title('Kategori')] class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public bool $showForm = false;

    // Locked: ID yang sedang diedit tidak bisa dipalsukan dari browser.
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';
    public string $slug = '';
    public string $description = '';
    public bool $slugTouched = false;
    public bool $featured = false;

    // Definisi field tambahan artikel untuk kategori ini (disimpan di categories.field_schema).
    // Satu baris: uid (hanya untuk tampilan), id (kosong = field baru), key, label, type, required, options, help, keyTouched.
    public array $fields = [];

    // Jumlah artikel yang sudah mengisi tiap field: id field => jumlah. Hanya untuk peringatan; tidak dipercaya server.
    #[Locked]
    public array $usage = [];

    // Dicek di SETIAP request Livewire (render pertama maupun update/aksi),
    // bukan cuma saat halaman dibuka.
    public function boot(): void
    {
        $this->authorizeAdmin();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedName(): void
    {
        if ($this->editingId === null && ! $this->slugTouched) {
            $this->slug = Str::slug($this->name);
        }
    }

    public function updatedSlug(): void
    {
        $this->slugTouched = true;
    }

    // $key berbentuk "2.label". Key field baru ikut dibuat otomatis dari label sampai admin mengubahnya sendiri.
    public function updatedFields($value, $key): void
    {
        [$i, $prop] = array_pad(explode('.', (string) $key, 2), 2, null);

        if (! isset($this->fields[$i]) || ! is_array($this->fields[$i])) {
            return;
        }

        if ($prop === 'key') {
            $this->fields[$i]['keyTouched'] = true;
        }

        if ($prop === 'label' && ($this->fields[$i]['id'] ?? '') === '' && empty($this->fields[$i]['keyTouched'])) {
            $this->fields[$i]['key'] = CategoryFieldSchema::makeKey(is_scalar($value) ? (string) $value : '');
        }
    }

    // Kolom categories.field_schema dan articles.field_values sudah ada di database?
    #[Computed]
    public function schemaReady(): bool
    {
        return CategoryFieldSchema::columnExists();
    }

    #[Computed]
    public function categories()
    {
        $term = trim($this->search);
        // Escape wildcard LIKE supaya input "%" atau "_" tidak jadi pola.
        $like = '%' . addcslashes($term, '\\%_') . '%';

        $page = Category::query()
            ->withCount('articles')
            ->when($term !== '', fn ($q) => $q->where(
                fn ($q) => $q->where('name', 'like', $like)->orWhere('slug', 'like', $like)
            ))
            ->orderBy('name')
            ->paginate(10);

        $page->getCollection()->each(
            fn (Category $c) => $c->setAttribute('fields_count', count(CategoryFieldSchema::for($c)))
        );

        return $page;
    }

    public function create(): void
    {
        $this->authorizeAdmin();
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorizeAdmin();
        $category = Category::findOrFail($id);

        $this->resetValidation();
        $this->editingId = $category->id;
        $this->name = $category->name;
        $this->slug = $category->slug;
        $this->description = $category->description;
        $this->featured = (bool) $category->is_featured;
        $this->slugTouched = true;

        $defs = CategoryFieldSchema::for($category);

        $this->fields = array_map(fn (array $d) => [
            'uid' => Str::random(8),
            'id' => $d['id'],
            'key' => $d['key'],
            'label' => $d['label'],
            'type' => $d['type'],
            'required' => $d['required'],
            'options' => implode("\n", $d['options'] ?? []),
            'help' => $d['help'] ?? '',
            'keyTouched' => true,
        ], $defs);

        $this->usage = $this->countUsage($category->id, $defs);
        $this->showForm = true;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function addField(): void
    {
        $this->authorizeAdmin();

        if (count($this->fields) < CategoryFieldSchema::MAX_FIELDS) {
            $this->fields[] = $this->blankField();
        }
    }

    public function removeField(int $index): void
    {
        $this->authorizeAdmin();

        if (isset($this->fields[$index])) {
            unset($this->fields[$index]);
            $this->fields = array_values($this->fields);
            $this->resetValidation('fields');
        }
    }

    public function moveField(int $index, string $direction): void
    {
        $this->authorizeAdmin();

        $to = $direction === 'up' ? $index - 1 : ($direction === 'down' ? $index + 1 : null);

        if ($to === null || ! isset($this->fields[$index], $this->fields[$to])) {
            return;
        }

        [$this->fields[$index], $this->fields[$to]] = [$this->fields[$to], $this->fields[$index]];
        $this->resetValidation('fields');
    }

    public function save(): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $editing = $this->editingId ? Category::findOrFail($this->editingId) : null;

        $this->name = trim($this->name);
        $this->slug = Str::lower(trim($this->slug));
        $this->description = trim($this->description);

        // Semua kategori memakai field tambahan; kalau kolom field_schema belum ada, bagian ini dilewati.
        $withFields = $this->schemaReady;

        $rules = [
            'name' => ['required', 'string', 'max:100', Rule::unique('categories', 'name')->ignore($editing?->id)],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($editing?->id)],
            'description' => ['required', 'string', 'max:500'],
            'featured' => ['boolean'],
        ];

        $messages = [
            'name.required' => 'Nama kategori wajib diisi.',
            'name.unique' => 'Nama kategori sudah dipakai.',
            'slug.required' => 'Slug wajib diisi.',
            'slug.regex' => 'Slug hanya boleh huruf kecil, angka, dan tanda hubung (contoh: maritime-events).',
            'slug.unique' => 'Slug sudah dipakai kategori lain.',
            'description.required' => 'Deskripsi wajib diisi.',
            'description.max' => 'Deskripsi maksimal 500 karakter.',
        ];

        if ($withFields) {
            $this->normalizeFields($editing);

            $rules += [
                'fields' => ['array', 'max:' . CategoryFieldSchema::MAX_FIELDS],
                'fields.*.label' => ['required', 'string', 'max:100'],
                'fields.*.key' => ['required', 'string', 'max:50', 'regex:' . CategoryFieldSchema::KEY_PATTERN],
                'fields.*.type' => ['required', Rule::in(array_keys(CategoryFieldSchema::TYPES))],
                'fields.*.required' => ['boolean'],
                'fields.*.options' => ['nullable', 'string', 'max:3000'],
                'fields.*.help' => ['nullable', 'string', 'max:200'],
            ];

            $messages += [
                'fields.max' => 'Maksimal ' . CategoryFieldSchema::MAX_FIELDS . ' field per kategori.',
                'fields.*.label.required' => 'Label field wajib diisi.',
                'fields.*.label.max' => 'Label maksimal 100 karakter.',
                'fields.*.key.required' => 'Key field wajib diisi.',
                'fields.*.key.regex' => 'Key hanya huruf kecil, angka, dan garis bawah, diawali huruf (contoh: link_daftar).',
                'fields.*.options.max' => 'Daftar pilihan terlalu panjang.',
                'fields.*.help.max' => 'Petunjuk maksimal 200 karakter.',
            ];
        }

        $this->validate($rules, $messages);

        if ($withFields && ! $this->fieldsAreConsistent()) {
            return;
        }

        $data = [
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
        ];

        $trash = []; // file milik field yang dihapus: dibuang dari disk HANYA setelah database berhasil diubah

        try {
            [$category, $action] = DB::transaction(function () use ($editing, $data, $withFields, &$trash) {
                // Kunci baris kategori supaya dua admin tidak mengubah daftar field bersamaan.
                $row = $editing ? Category::whereKey($editing->id)->lockForUpdate()->firstOrFail() : null;
                $wasFeatured = (bool) $row?->is_featured;

                if ($row) {
                    $row->update($data);
                    $action = 'updated';
                } else {
                    $row = Category::create($data);
                    $action = 'created';
                }

                $row->forceFill([
                    'is_featured' => $this->featured,
                    'featured_order' => $this->featured ? ($wasFeatured ? $row->featured_order : (int) Category::where('is_featured', true)->max('featured_order') + 1) : 0,
                ])->save();

                if ($withFields) {
                    $this->applySchema($row, $trash);
                }

                return [$row, $action];
            });
        } catch (UniqueConstraintViolationException) {
            // Cadangan kalau dua admin menyimpan slug yang sama di waktu bersamaan.
            $this->addError('slug', 'Slug sudah dipakai kategori lain.');

            return;
        }

        $this->discardFiles($trash);

        Log::info("admin.category.{$action}", [
            'admin_id' => auth()->id(),
            'category_id' => $category->id,
            'slug' => $category->slug,
            'field_count' => $withFields ? count($this->fields) : null,
            'ip' => request()->ip(),
        ]);

        $this->dispatch('notify', message: $action === 'created' ? 'Kategori ditambahkan.' : 'Kategori diperbarui.', type: 'success');
        $this->resetForm();
    }

    // Tombol bintang di daftar: tambah / cabut penanda unggulan.
    public function toggleFeatured(int $id): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $category = Category::findOrFail($id);

        if ($category->is_featured) {
            $category->forceFill(['is_featured' => false, 'featured_order' => 0])->save();
            $this->dispatch('notify', message: 'Dihapus dari unggulan.', type: 'success');

            return;
        }

        $category->forceFill(['is_featured' => true, 'featured_order' => (int) Category::where('is_featured', true)->max('featured_order') + 1])->save();
        $this->dispatch('notify', message: 'Kategori dijadikan unggulan.', type: 'success');
    }

    public function delete(int $id): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $category = Category::withCount('articles')->findOrFail($id);

        // FK articles.category_id memakai cascadeOnDelete: tanpa blokir ini,
        // menghapus kategori ikut menghapus SEMUA artikelnya.
        if ($category->articles_count > 0) {
            $this->dispatch('notify', message: "Masih ada {$category->articles_count} artikel di kategori ini. Pindahkan atau hapus dulu.", type: 'error');

            return;
        }

        $category->delete();

        Log::warning('admin.category.deleted', [
            'admin_id' => auth()->id(),
            'category_id' => $id,
            'slug' => $category->slug,
            'ip' => request()->ip(),
        ]);

        if ($this->editingId === $id) {
            $this->resetForm();
        }

        $this->dispatch('notify', message: 'Kategori dihapus.', type: 'success');
    }

    // ---------- Field tambahan ----------

    private function blankField(): array
    {
        return [
            'uid' => Str::random(8),
            'id' => '',
            'key' => '',
            'label' => '',
            'type' => 'text',
            'required' => false,
            'options' => '',
            'help' => '',
            'keyTouched' => false,
        ];
    }

    // Merapikan isi $fields yang datang dari browser. Field lama dikenali lewat id dan jenisnya selalu diambil
    // dari database (jenis tidak bisa diubah); id yang tidak dikenal ditolak.
    private function normalizeFields(?Category $editing): void
    {
        $str = fn ($v) => is_scalar($v) ? (string) $v : '';

        $types = $editing ? array_column(CategoryFieldSchema::for($editing), 'type', 'id') : [];
        $usedIds = [];
        $rows = [];

        foreach ($this->fields as $f) {
            abort_unless(is_array($f), 422);

            $id = $str($f['id'] ?? '');
            $type = $str($f['type'] ?? 'text');

            if ($id !== '') {
                abort_unless(isset($types[$id]) && ! isset($usedIds[$id]), 422);
                $usedIds[$id] = true;
                $type = $types[$id];
            }

            $label = trim($str($f['label'] ?? ''));
            $key = Str::lower(trim($str($f['key'] ?? '')));

            if ($key === '') {
                $key = CategoryFieldSchema::makeKey($label);
            }

            $rows[] = [
                'uid' => $str($f['uid'] ?? '') ?: Str::random(8),
                'id' => $id,
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'required' => (bool) ($f['required'] ?? false),
                'options' => $str($f['options'] ?? ''),
                'help' => trim($str($f['help'] ?? '')),
                'keyTouched' => (bool) ($f['keyTouched'] ?? false),
            ];
        }

        $this->fields = $rows;
    }

    // Pemeriksaan yang tidak bisa dilakukan aturan biasa: key ganda dan daftar pilihan.
    private function fieldsAreConsistent(): bool
    {
        $seen = [];

        foreach ($this->fields as $i => $f) {
            if (isset($seen[$f['key']])) {
                $this->addError("fields.$i.key", "Key '{$f['key']}' dipakai dua kali.");

                return false;
            }

            $seen[$f['key']] = true;

            if ($f['type'] !== 'select') {
                continue;
            }

            $options = CategoryFieldSchema::options($f['options']);

            if (count($options) < 2) {
                $this->addError("fields.$i.options", 'Isi minimal 2 pilihan, satu per baris.');

                return false;
            }

            if (count($options) > CategoryFieldSchema::MAX_OPTIONS) {
                $this->addError("fields.$i.options", 'Maksimal ' . CategoryFieldSchema::MAX_OPTIONS . ' pilihan.');

                return false;
            }

            foreach ($options as $option) {
                if (mb_strlen($option) > 100) {
                    $this->addError("fields.$i.options", 'Tiap pilihan maksimal 100 karakter.');

                    return false;
                }
            }
        }

        return true;
    }

    // Dipanggil di dalam transaksi, dengan baris kategori yang sudah dikunci.
    private function applySchema(Category $row, array &$trash): void
    {
        $persisted = CategoryFieldSchema::for($row);
        $byId = array_column($persisted, null, 'id');

        $new = [];
        $usedIds = [];

        foreach ($this->fields as $f) {
            if ($f['id'] !== '') {
                // Field ini sudah dihapus admin lain saat form terbuka.
                abort_unless(isset($byId[$f['id']]) && ! isset($usedIds[$f['id']]), 422);
                $id = $f['id'];
                $type = $byId[$id]['type'];
            } else {
                do {
                    $id = Str::lower(Str::random(8));
                } while (isset($usedIds[$id]) || isset($byId[$id]));

                $type = $f['type'];
            }

            $usedIds[$id] = true;

            $new[] = [
                'id' => $id,
                'key' => $f['key'],
                'label' => $f['label'],
                'type' => $type,
                'required' => (bool) $f['required'],
                'options' => $type === 'select' ? CategoryFieldSchema::options($f['options']) : null,
                'help' => $f['help'] !== '' ? $f['help'] : null,
            ];
        }

        $this->migrateValues($row->id, $persisted, $new, $trash);

        DB::table('categories')->where('id', $row->id)->update([
            'field_schema' => $new === [] ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    // Isi lama di artikel ikut disesuaikan: key yang diganti namanya dipindahkan, field yang dihapus dibuang.
    // Key yang tidak termasuk definisi mana pun dibiarkan (nanti terbaca kalau admin membuat field dengan key yang sama).
    // File milik field berjenis file yang dihapus dikumpulkan di $trash (path di disk publik).
    private function migrateValues(int $categoryId, array $persisted, array $new, array &$trash): void
    {
        $newById = array_column($new, null, 'id');
        $oldKeys = array_column($persisted, 'key');
        $map = []; // key lama => key baru, hanya untuk field yang masih ada

        foreach ($persisted as $p) {
            if (isset($newById[$p['id']])) {
                $map[$p['key']] = $newById[$p['id']]['key'];
            }
        }

        // Key field berjenis file yang dihapus: path file-nya ikut dibuang.
        $removedFileKeys = [];

        foreach ($persisted as $p) {
            if ($p['type'] === 'file' && ! isset($newById[$p['id']])) {
                $removedFileKeys[] = $p['key'];
            }
        }

        $renamed = array_filter($map, fn ($newKey, $oldKey) => $newKey !== $oldKey, ARRAY_FILTER_USE_BOTH);

        if ($renamed === [] && count($map) === count($persisted)) {
            return; // tidak ada key yang berubah atau dihapus
        }

        DB::table('articles')
            ->where('category_id', $categoryId)
            ->select('id', 'field_values')
            ->chunkById(200, function ($rows) use ($oldKeys, $map, $removedFileKeys, &$trash) {
                foreach ($rows as $r) {
                    $values = CategoryFieldSchema::values($r->field_values);

                    if ($values === []) {
                        continue;
                    }

                    foreach ($removedFileKeys as $fileKey) {
                        if (is_string($values[$fileKey] ?? null)) {
                            $trash[] = $values[$fileKey];
                        }
                    }

                    $out = [];

                    foreach ($values as $k => $v) {
                        if (! in_array($k, $oldKeys, true)) {
                            $out[$k] = $v;
                        }
                    }

                    // Semua key baru dibaca dari nilai LAMA, jadi tukar nama (a->b, b->a) tidak saling menimpa.
                    foreach ($map as $oldKey => $newKey) {
                        if (array_key_exists($oldKey, $values)) {
                            $out[$newKey] = $values[$oldKey];
                        }
                    }

                    $encoded = $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE);

                    if ($encoded !== json_encode($values, JSON_UNESCAPED_UNICODE)) {
                        // updated_at ikut naik supaya form edit yang sedang terbuka menolak simpan dengan data usang.
                        DB::table('articles')->where('id', $r->id)->update([
                            'field_values' => $encoded,
                            'updated_at' => now(),
                        ]);
                    }
                }
            }, 'id');
    }

    // Hanya menghapus file di folder resources/ pada disk publik; path lain diabaikan.
    private function discardFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (! is_string($path) || $path === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) || str_contains(urldecode($path), '..')) {
                continue;
            }

            $path = preg_replace('#^/?storage/#', '', ltrim($path, '/'));

            if (str_starts_with($path, 'resources/')) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    // Berapa artikel yang sudah mengisi tiap field (id field => jumlah).
    private function countUsage(int $categoryId, array $defs): array
    {
        $counts = array_fill_keys(array_column($defs, 'id'), 0);

        if ($defs === []) {
            return $counts;
        }

        $rows = DB::table('articles')
            ->where('category_id', $categoryId)
            ->pluck('field_values');

        foreach ($rows as $raw) {
            $values = CategoryFieldSchema::values($raw);

            if ($values === []) {
                continue;
            }

            foreach ($defs as $d) {
                if (isset($values[$d['key']]) && $values[$d['key']] !== '') {
                    $counts[$d['id']]++;
                }
            }
        }

        return $counts;
    }

    private function resetForm(): void
    {
        $this->reset('showForm', 'editingId', 'name', 'slug', 'description', 'slugTouched', 'featured', 'fields', 'usage');
        $this->resetValidation();
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    // Otorisasi + pembatasan laju untuk aksi yang mengubah data (30 aksi/menit/admin).
    private function allowMutation(): bool
    {
        $this->authorizeAdmin();

        $key = 'admin-category-mutate|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->dispatch('notify', message: 'Terlalu banyak aksi. Coba lagi sebentar lagi.', type: 'error');

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    public function render()
    {
        return $this->view([]);
    }
};
?>

@php
    $fieldInput = 'w-full px-3 py-2 border border-slate-200 rounded-lg bg-white text-sm focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b]';
    $fieldLabel = 'block text-xs font-semibold text-[#33465c] mb-1';
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <input
            type="search"
            wire:model.live.debounce.400ms="search"
            placeholder="Cari nama atau slug..."
            aria-label="Cari kategori"
            class="w-full sm:max-w-xs px-4 py-2.5 border border-slate-200 rounded-lg bg-white text-base sm:text-sm focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b]"
        >
        <button type="button" wire:click="create" class="cursor-pointer rounded-lg bg-[#0a3768] px-5 py-2.5 text-center text-sm font-semibold text-white hover:bg-[#06254a] transition">
            + Tambah Kategori
        </button>
    </div>

    @if($showForm)
        <form wire:submit="save" wire:keydown.escape="cancel" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })" class="scroll-mt-4 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6 space-y-5" novalidate>
            <h2 class="font-serif text-xl font-bold text-[#10243a]">{{ $editingId ? 'Edit Kategori' : 'Kategori Baru' }}</h2>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="cat-name" class="block text-sm font-semibold text-[#33465c] mb-1">Nama</label>
                    <input id="cat-name" type="text" wire:model.live.debounce.300ms="name" maxlength="100" autofocus
                        class="w-full px-4 py-2.5 border rounded-lg focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b] @error('name') border-red-400 @else border-slate-200 @enderror">
                    @error('name') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="cat-slug" class="block text-sm font-semibold text-[#33465c] mb-1">Slug (bagian URL)</label>
                    <input id="cat-slug" type="text" wire:model.live.debounce.300ms="slug" maxlength="100"
                        class="w-full px-4 py-2.5 border rounded-lg focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b] @error('slug') border-red-400 @else border-slate-200 @enderror">
                    @error('slug') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div>
                <label for="cat-desc" class="block text-sm font-semibold text-[#33465c] mb-1">Deskripsi</label>
                <textarea id="cat-desc" wire:model="description" rows="3" maxlength="500"
                    class="w-full px-4 py-2.5 border rounded-lg focus:outline-none focus:ring focus:ring-[#d7a72b]/40 focus:border-[#d7a72b] @error('description') border-red-400 @else border-slate-200 @enderror"></textarea>
                @error('description') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="flex cursor-pointer items-start gap-2 text-sm">
                    <input type="checkbox" wire:model="featured" class="mt-0.5 size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                    <span>
                        <span class="font-semibold text-[#33465c]">Tampilkan sebagai kategori unggulan</span>
                        <span class="block text-xs text-slate-500">Muncul di home page.</span>
                    </span>
                </label>
            </div>

            {{-- ===== Field tambahan artikel ===== --}}
            <section class="space-y-4 border-t border-slate-100 pt-5" aria-labelledby="fields-heading">
                <div>
                    <h3 id="fields-heading" class="font-serif text-lg font-bold text-[#10243a]">Field tambahan artikel</h3>
                    <p class="text-sm text-slate-500">Atur kolom apa saja yang diisi saat menambah artikel di kategori ini. Di form artikel, admin hanya mengisi nilainya.</p>
                </div>

                @if(! $this->schemaReady)
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Dua kolom JSON belum ada di database. Tambahkan <code class="font-mono">$table-&gt;json('field_schema')-&gt;nullable();</code> di migration
                        <code class="font-mono">categories</code> dan <code class="font-mono">$table-&gt;json('field_values')-&gt;nullable();</code> di migration
                        <code class="font-mono">articles</code>, lalu jalankan ulang migrasinya.
                    </div>
                @else
                    @forelse($fields as $i => $f)
                        @php
                            $isSaved = ($f['id'] ?? '') !== '';
                            $used = $isSaved ? (int) ($usage[$f['id']] ?? 0) : 0;
                        @endphp

                        <div wire:key="field-{{ $f['uid'] }}" class="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:p-4">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-bold uppercase tracking-wide text-slate-500">Field {{ $i + 1 }}</span>
                                <div class="flex items-center gap-1">
                                    <button type="button" wire:click="moveField({{ $i }}, 'up')" @disabled($i === 0) aria-label="Naikkan field {{ $i + 1 }}"
                                        class="rounded-md px-2 py-1 text-slate-500 hover:bg-white disabled:opacity-30">&uarr;</button>
                                    <button type="button" wire:click="moveField({{ $i }}, 'down')" @disabled($i === count($fields) - 1) aria-label="Turunkan field {{ $i + 1 }}"
                                        class="rounded-md px-2 py-1 text-slate-500 hover:bg-white disabled:opacity-30">&darr;</button>
                                    <button type="button" wire:click="removeField({{ $i }})"
                                        @if($used > 0) wire:confirm="Hapus field ini? Isinya di {{ $used }} artikel akan ikut dihapus saat Anda menekan Simpan." @endif
                                        aria-label="Hapus field {{ $i + 1 }}"
                                        class="rounded-md px-2 py-1 text-red-600 hover:bg-white">&times;</button>
                                </div>
                            </div>

                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label for="f-label-{{ $f['uid'] }}" class="{{ $fieldLabel }}">Label (yang tampil di form)</label>
                                    <input id="f-label-{{ $f['uid'] }}" type="text" wire:model.live.debounce.300ms="fields.{{ $i }}.label" maxlength="100" placeholder="Tanggal acara"
                                        class="{{ $fieldInput }} @error("fields.$i.label") border-red-400 @enderror">
                                    @error("fields.$i.label") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>

                                <div>
                                    <label for="f-key-{{ $f['uid'] }}" class="{{ $fieldLabel }}">Key (nama kolom)</label>
                                    <input id="f-key-{{ $f['uid'] }}" type="text" wire:model.live.debounce.300ms="fields.{{ $i }}.key" maxlength="50" placeholder="tanggal_acara" autocapitalize="none" spellcheck="false"
                                        class="{{ $fieldInput }} font-mono @error("fields.$i.key") border-red-400 @enderror">
                                    @error("fields.$i.key") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                    @if($isSaved)
                                        <p class="mt-1 text-xs text-slate-400">Mengubah key memindahkan isi lama di artikel ke key baru.</p>
                                    @endif
                                </div>

                                <div>
                                    <label for="f-type-{{ $f['uid'] }}" class="{{ $fieldLabel }}">Jenis isian</label>
                                    <select id="f-type-{{ $f['uid'] }}" wire:model.live="fields.{{ $i }}.type" @disabled($isSaved) class="{{ $fieldInput }} disabled:bg-slate-100 disabled:text-slate-500">
                                        @foreach(\App\Support\CategoryFieldSchema::TYPES as $value => $text)
                                            <option value="{{ $value }}">{{ $text }}</option>
                                        @endforeach
                                    </select>
                                    @if($isSaved)
                                        <p class="mt-1 text-xs text-slate-400">Jenis tidak bisa diubah. Hapus lalu buat field baru kalau perlu.</p>
                                    @endif
                                </div>

                                <div class="flex items-end pb-2">
                                    <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-700">
                                        <input type="checkbox" wire:model="fields.{{ $i }}.required" class="size-4 rounded border-slate-300 text-[#0a3768] focus:ring-[#d7a72b]">
                                        Wajib diisi
                                    </label>
                                </div>
                            </div>

                            @if(($f['type'] ?? '') === 'file')
                                <p class="text-xs text-slate-500">Admin mengunggah file saat mengisi artikel: PDF, Word, Excel, PowerPoint, atau ZIP, maksimal 10 MB.</p>
                            @endif

                            @if(($f['type'] ?? '') === 'select')
                                <div>
                                    <label for="f-opt-{{ $f['uid'] }}" class="{{ $fieldLabel }}">Pilihan <span class="font-normal text-slate-400">(satu per baris, minimal 2)</span></label>
                                    <textarea id="f-opt-{{ $f['uid'] }}" wire:model="fields.{{ $i }}.options" rows="4" maxlength="3000"
                                        class="{{ $fieldInput }} @error("fields.$i.options") border-red-400 @enderror"></textarea>
                                    @error("fields.$i.options") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                            @endif

                            <div>
                                <label for="f-help-{{ $f['uid'] }}" class="{{ $fieldLabel }}">Petunjuk <span class="font-normal text-slate-400">(opsional)</span></label>
                                <input id="f-help-{{ $f['uid'] }}" type="text" wire:model="fields.{{ $i }}.help" maxlength="200"
                                    class="{{ $fieldInput }} @error("fields.$i.help") border-red-400 @enderror">
                                @error("fields.$i.help") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>

                            @if($used > 0)
                                <p class="text-xs text-slate-500">Sudah terisi di {{ $used }} artikel.</p>
                            @endif
                        </div>
                    @empty
                        <p class="rounded-lg border border-dashed border-slate-300 px-4 py-6 text-center text-sm text-slate-500">
                            Belum ada field tambahan. Artikel di kategori ini hanya berisi judul, ringkasan, dan isi.
                        </p>
                    @endforelse

                    @error('fields') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror

                    <div class="flex items-center justify-between gap-3">
                        @if(count($fields) < \App\Support\CategoryFieldSchema::MAX_FIELDS)
                            <button type="button" wire:click="addField" class="text-sm font-semibold text-[#1474bd] hover:underline">+ Tambah field</button>
                        @else
                            <span class="text-xs text-slate-500">Batas {{ \App\Support\CategoryFieldSchema::MAX_FIELDS }} field tercapai.</span>
                        @endif
                        <span class="text-xs tabular-nums text-slate-400">{{ count($fields) }}/{{ \App\Support\CategoryFieldSchema::MAX_FIELDS }}</span>
                    </div>

                    <p class="text-xs text-slate-400">Perubahan baru berlaku setelah menekan Simpan. Menghapus field atau mengganti key juga mengubah isi di artikel yang sudah ada.</p>
                @endif
            </section>

            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:gap-3">
                <button type="submit" wire:loading.attr="disabled" wire:target="save"
                    class="w-full rounded-lg bg-[#d7a72b] px-5 py-2.5 text-sm font-extrabold sm:w-auto text-[#10243a] hover:brightness-95 transition disabled:opacity-60">
                    <span wire:loading.remove wire:target="save">Simpan</span>
                    <span wire:loading wire:target="save">Menyimpan...</span>
                </button>
                <button type="button" wire:click="cancel" class="w-full px-4 py-2.5 text-sm font-semibold text-slate-600 hover:text-[#1474bd] sm:w-auto">Batal</button>
            </div>
        </form>
    @endif

    <div wire:loading.class="opacity-60" wire:target="search,gotoPage,nextPage,previousPage" class="overflow-hidden rounded-2xl border border-slate-200 bg-white transition-opacity">

        {{-- Tablet / desktop: tabel --}}
        <div class="hidden overflow-x-auto md:block">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs font-bold uppercase tracking-wide text-slate-500">
                    <tr>
                        <th scope="col" class="px-5 py-3">Kategori</th>
                        <th scope="col" class="px-5 py-3">Slug</th>
                        <th scope="col" class="px-5 py-3 text-right">Artikel</th>
                        <th scope="col" class="px-5 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($this->categories as $category)
                        <tr wire:key="category-{{ $category->id }}">
                            <td class="px-5 py-4">
                                <div class="font-semibold text-[#10243a]">
                                    @if($category->is_featured)<span class="mr-1 text-[#d7a72b]" title="Kategori unggulan" aria-label="Kategori unggulan">★</span>@endif{{ $category->name }}
                                    @if($category->fields_count > 0)
                                        <span class="ml-1 rounded-full bg-[#eaf3fb] px-2 py-0.5 text-xs font-semibold text-[#1474bd]">{{ $category->fields_count }} field tambahan</span>
                                    @endif
                                </div>
                                <div class="mt-0.5 max-w-md truncate text-slate-500">{{ $category->description }}</div>
                            </td>
                            <td class="px-5 py-4 font-mono text-xs text-slate-600">{{ $category->slug }}</td>
                            <td class="px-5 py-4 text-right tabular-nums">{{ $category->articles_count }}</td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button type="button" wire:click="toggleFeatured({{ $category->id }})" class="mr-4 font-semibold text-[#8a6a0f] hover:underline">{{ $category->is_featured ? '★ Lepas' : '☆ Unggulkan' }}</button>
                                <button type="button" wire:click="edit({{ $category->id }})" class="font-semibold text-[#1474bd] hover:underline">Edit</button>
                                <button type="button"
                                    wire:click="delete({{ $category->id }})"
                                    wire:confirm="Hapus kategori '{{ $category->name }}'? Tindakan ini tidak bisa dibatalkan."
                                    class="ml-4 font-semibold text-red-600 hover:underline">Hapus</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-12 text-center text-slate-400">Belum ada kategori yang cocok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- HP: daftar kartu --}}
        <div class="divide-y divide-slate-100 md:hidden">
            @forelse($this->categories as $category)
                <article wire:key="category-card-{{ $category->id }}" class="space-y-3 p-4">
                    <div class="flex items-start justify-between gap-3">
                        <h3 class="min-w-0 font-semibold text-[#10243a]">@if($category->is_featured)<span class="mr-1 text-[#d7a72b]" aria-label="Kategori unggulan">★</span>@endif{{ $category->name }}</h3>
                        <span class="shrink-0 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold tabular-nums text-slate-600">
                            {{ $category->articles_count }} artikel
                        </span>
                    </div>

                    <p class="line-clamp-2 text-sm text-slate-500">{{ $category->description }}</p>

                    <div class="flex flex-wrap items-center gap-2">
                        <p class="truncate font-mono text-xs text-slate-500">/{{ $category->slug }}</p>
                        @if($category->fields_count > 0)
                            <span class="rounded-full bg-[#eaf3fb] px-2 py-0.5 text-xs font-semibold text-[#1474bd]">{{ $category->fields_count }} field tambahan</span>
                        @endif
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <button type="button" wire:click="toggleFeatured({{ $category->id }})"
                            class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-[#8a6a0f] hover:bg-slate-50">{{ $category->is_featured ? '★ Lepas' : '☆ Unggul' }}</button>
                        <button type="button" wire:click="edit({{ $category->id }})"
                            class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-[#1474bd] hover:bg-slate-50">Edit</button>
                        <button type="button"
                            wire:click="delete({{ $category->id }})"
                            wire:confirm="Hapus kategori '{{ $category->name }}'? Tindakan ini tidak bisa dibatalkan."
                            class="rounded-lg border border-red-200 px-3 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">Hapus</button>
                    </div>
                </article>
            @empty
                <p class="px-4 py-12 text-center text-sm text-slate-400">Belum ada kategori yang cocok.</p>
            @endforelse
        </div>
    </div>

    <div>{{ $this->categories->links() }}</div>
</div>