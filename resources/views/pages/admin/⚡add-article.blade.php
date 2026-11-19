<?php

use App\Models\Article;
use App\Models\ArticleCareer;
use App\Models\ArticleCustom;
use App\Models\ArticleEducation;
use App\Models\ArticleGuide;
use App\Models\ArticleJob;
use App\Models\ArticleResource;
use App\Models\Category;
use App\Support\HtmlCleaner;
use Carbon\Carbon;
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
use Throwable;

new #[Layout('layouts::admin')] #[Title('Dashboard Admin — Tambah Artikel')] class extends Component
{
    use WithFileUploads;

    // Kategori yang punya tabel detail sendiri. Kategori lain = jalur custom (JSON).
    private const TYPED = ['career', 'guide', 'education', 'jobs', 'resources'];
    private const CAREER_STAGES = ['cadet', 'mualim_iii', 'mualim_ii', 'mualim_i', 'captain'];
    private const JOB_TYPES = ['full_time', 'part_time', 'contract', 'internship'];

    // --- umum ---
    public ?int $categoryId = null;
    public string $title = '';
    public string $slug = '';
    public string $excerpt = '';
    public string $content = '';
    public string $publishedAt = '';
    public bool $slugTouched = false;
    public bool $featured = false;
    public $thumbnail = null;

    // --- career ---
    public string $careerStage = '';
    public string $topic = '';

    // --- guide ---
    public string $certificateCode = '';
    public string $applicableRank = '';

    // --- education ---
    public string $provider = '';
    public string $deadline = '';
    public string $fundingAmount = '';
    public string $applicationUrl = '';

    // --- jobs ---
    public string $companyName = '';
    public string $location = '';
    public string $applyUrl = '';
    public string $salaryRange = '';
    public string $jobType = '';

    // --- resources ---
    public $resourceFile = null;

    // --- custom (kategori buatan admin) ---
    public string $customName = '';
    public string $customSlug = '';
    public array $customFields = [['key' => '', 'value' => '']];

    // Dicek di SETIAP request Livewire (termasuk upload & update field).
    public function boot(): void
    {
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    #[Computed]
    public function categories()
    {
        return Category::orderBy('name')->get(['id', 'name', 'slug']);
    }

    // Jenis form yang tampil, ditentukan dari data DB (bukan dari input browser).
    #[Computed]
    public function kind(): ?string
    {
        if (! $this->categoryId) {
            return null;
        }

        $slug = $this->categories->firstWhere('id', $this->categoryId)?->slug;

        if ($slug === null) {
            return null;
        }

        return in_array($slug, self::TYPED, true) ? $slug : 'custom';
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
        // Ganti kategori = field kategori lama dibuang supaya tidak ikut tersimpan/ter-validasi.
        $this->resetValidation();
        $this->reset(
            'careerStage', 'topic', 'certificateCode', 'applicableRank',
            'provider', 'deadline', 'fundingAmount', 'applicationUrl',
            'companyName', 'location', 'applyUrl', 'salaryRange', 'jobType',
            'resourceFile', 'customName', 'customSlug', 'customFields',
        );
        $this->customFields = [['key' => '', 'value' => '']];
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

    public function updatedResourceFile(): void
    {
        try {
            $this->validateOnly('resourceFile', ['resourceFile' => $this->resourceRules()]);
        } catch (ValidationException $e) {
            $this->reset('resourceFile');
            throw $e;
        }
    }

    public function addField(): void
    {
        if (count($this->customFields) < 20) {
            $this->customFields[] = ['key' => '', 'value' => ''];
        }
    }

    public function removeField(int $index): void
    {
        unset($this->customFields[$index]);
        $this->customFields = array_values($this->customFields);

        if ($this->customFields === []) {
            $this->customFields = [['key' => '', 'value' => '']];
        }
    }

    private function thumbnailRules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'];
    }

    private function resourceRules(): array
    {
        return ['required', 'file', 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,zip', 'max:10240'];
    }

    private function rules(): array
    {
        $rules = [
            'categoryId' => ['required', 'integer', Rule::exists('categories', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('articles', 'slug')],
            'excerpt' => ['required', 'string', 'max:300'],
            'content' => ['required', 'string', 'max:200000'],
            'publishedAt' => ['nullable', 'date'],
            'thumbnail' => $this->thumbnailRules(),
        ];

        $rules += match ($this->kind) {
            'career' => [
                'careerStage' => ['nullable', Rule::in(self::CAREER_STAGES)],
                'topic' => ['nullable', 'string', 'max:255'],
            ],
            'guide' => [
                'certificateCode' => ['nullable', 'string', 'max:100'],
                'applicableRank' => ['nullable', 'string', 'max:100'],
            ],
            'education' => [
                'provider' => ['required', 'string', 'max:255'],
                'deadline' => ['required', 'date'],
                'fundingAmount' => ['nullable', 'string', 'max:100'],
                'applicationUrl' => ['nullable', 'url:http,https', 'max:255'],
            ],
            'jobs' => [
                'companyName' => ['required', 'string', 'max:255'],
                'location' => ['nullable', 'string', 'max:255'],
                'applyUrl' => ['required', 'url:http,https', 'max:255'],
                'salaryRange' => ['nullable', 'string', 'max:100'],
                'jobType' => ['nullable', Rule::in(self::JOB_TYPES)],
            ],
            'resources' => [
                'resourceFile' => $this->resourceRules(),
            ],
            'custom' => [
                'customName' => ['required', 'string', 'max:100'],
                'customSlug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('article_customs', 'slug')],
                'customFields' => ['array', 'max:20'],
                'customFields.*.key' => ['nullable', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/'],
                'customFields.*.value' => ['nullable', 'string', 'max:500'],
            ],
            default => [],
        };

        return $rules;
    }

    private function messages(): array
    {
        return [
            'slug.regex' => 'Slug hanya boleh huruf kecil, angka, dan tanda hubung.',
            'slug.unique' => 'Slug sudah dipakai artikel lain.',
            'customSlug.regex' => 'Slug hanya boleh huruf kecil, angka, dan tanda hubung.',
            'customSlug.unique' => 'Slug tipe sudah dipakai artikel custom lain.',
            'customFields.*.key.regex' => 'Nama field hanya boleh huruf kecil, angka, dan garis bawah (contoh: link_daftar).',
            'applyUrl.url' => 'Link harus diawali http:// atau https://.',
            'applicationUrl.url' => 'Link harus diawali http:// atau https://.',
        ];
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
        $this->customSlug = Str::lower(trim($this->customSlug));

        $this->validate($this->rules(), $this->messages());

        // Unggulan hanya berlaku untuk artikel yang langsung diterbitkan.
        $makeFeatured = $this->featured && $status === 'published';

        // Bersihkan HTML di server; apa pun yang dikirim browser tidak dipercaya.
        $content = HtmlCleaner::clean($this->content);

        if (trim(strip_tags($content, '<img>')) === '') {
            $this->addError('content', 'Isi artikel tidak boleh kosong.');

            return;
        }

        $custom = [];
        if ($this->kind === 'custom') {
            foreach ($this->customFields as $i => $row) {
                $k = trim($row['key'] ?? '');
                $v = trim($row['value'] ?? '');

                if ($k === '' && $v === '') {
                    continue;
                }
                if ($k === '') {
                    $this->addError("customFields.$i.key", 'Nama field wajib diisi.');

                    return;
                }
                if (array_key_exists($k, $custom)) {
                    $this->addError("customFields.$i.key", "Nama field '$k' dipakai dua kali.");

                    return;
                }
                $custom[$k] = $v;
            }
        }

        $category = Category::findOrFail($this->categoryId);
        $stored = []; // file yang sudah ditulis ke disk, dihapus lagi kalau transaksi gagal

        try {
            $article = DB::transaction(function () use ($status, $content, $custom, $makeFeatured, &$stored) {
                $thumbUrl = null;
                if ($this->thumbnail) {
                    $path = $this->thumbnail->store('thumbnails', 'public');
                    $stored[] = $path;
                    $thumbUrl = Storage::disk('public')->url($path);
                }

                $publishedAt = $this->publishedAt !== '' ? Carbon::parse($this->publishedAt) : null;
                if ($status === 'published' && ! $publishedAt) {
                    $publishedAt = now();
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
                    'published_at' => $publishedAt,
                ]);

                if ($makeFeatured) {
                    $article->is_featured = true;
                    $article->featured_order = (int) Article::where('is_featured', true)->max('featured_order') + 1;
                    $article->save();
                }

                match ($this->kind) {
                    'career' => ArticleCareer::create([
                        'article_id' => $article->id,
                        'career_stage' => $this->careerStage ?: null,
                        'topic' => trim($this->topic) ?: null,
                    ]),
                    'guide' => ArticleGuide::create([
                        'article_id' => $article->id,
                        'certificate_code' => trim($this->certificateCode) ?: null,
                        'applicable_rank' => trim($this->applicableRank) ?: null,
                    ]),
                    'education' => ArticleEducation::create([
                        'article_id' => $article->id,
                        'provider' => trim($this->provider),
                        'deadline' => $this->deadline,
                        'funding_amount' => trim($this->fundingAmount) ?: null,
                        'application_url' => trim($this->applicationUrl) ?: null,
                    ]),
                    'jobs' => ArticleJob::create([
                        'article_id' => $article->id,
                        'company_name' => trim($this->companyName),
                        'location' => trim($this->location) ?: null,
                        'apply_url' => trim($this->applyUrl),
                        'salary_range' => trim($this->salaryRange) ?: null,
                        'job_type' => $this->jobType ?: null,
                    ]),
                    'resources' => (function () use ($article, &$stored) {
                        $path = $this->resourceFile->store('resources', 'public');
                        $stored[] = $path;

                        return ArticleResource::create([
                            'article_id' => $article->id,
                            'file_path' => $path,
                            'file_type' => $this->resourceFile->guessExtension(),
                            'file_size' => (int) ceil($this->resourceFile->getSize() / 1024),
                        ]);
                    })(),
                    default => ArticleCustom::create([
                        'article_id' => $article->id,
                        'name' => trim($this->customName),
                        'slug' => $this->customSlug,
                        'custom_fields' => $custom,
                    ]),
                };

                return $article;
            });
        } catch (UniqueConstraintViolationException) {
            Storage::disk('public')->delete($stored);
            $this->addError('slug', 'Slug (atau nama/slug tipe custom) sudah dipakai. Ganti lalu simpan lagi.');

            return;
        } catch (Throwable $e) {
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

            {{-- ===== FIELD KHUSUS KATEGORI ===== --}}
            <div wire:loading.class="opacity-60" wire:target="categoryId">
                @switch($this->kind)
                    @case('career')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail Career</h2>
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="careerStage" class="{{ $label }}">Tahap karier</label>
                                    <select id="careerStage" wire:model="careerStage" class="{{ $input }} border-slate-200">
                                        <option value="">— Pilih —</option>
                                        <option value="cadet">Cadet</option>
                                        <option value="mualim_iii">Mualim III</option>
                                        <option value="mualim_ii">Mualim II</option>
                                        <option value="mualim_i">Mualim I</option>
                                        <option value="captain">Captain</option>
                                    </select>
                                    @error('careerStage') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="topic" class="{{ $label }}">Topik</label>
                                    <input id="topic" type="text" wire:model="topic" maxlength="255" class="{{ $input }} border-slate-200">
                                    @error('topic') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        </section>
                        @break

                    @case('guide')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail Seafarer Guide</h2>
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="certificateCode" class="{{ $label }}">Kode sertifikat</label>
                                    <input id="certificateCode" type="text" wire:model="certificateCode" maxlength="100" placeholder="STCW, BST, COC" class="{{ $input }} border-slate-200">
                                    @error('certificateCode') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="applicableRank" class="{{ $label }}">Pangkat yang berlaku</label>
                                    <input id="applicableRank" type="text" wire:model="applicableRank" maxlength="100" placeholder="Deck Officer" class="{{ $input }} border-slate-200">
                                    @error('applicableRank') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        </section>
                        @break

                    @case('education')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail Education</h2>
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="provider" class="{{ $label }}">Penyelenggara</label>
                                    <input id="provider" type="text" wire:model="provider" maxlength="255" class="{{ $input }} @error('provider') border-red-400 @else border-slate-200 @enderror">
                                    @error('provider') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="deadline" class="{{ $label }}">Batas pendaftaran</label>
                                    <input id="deadline" type="date" wire:model="deadline" class="{{ $input }} @error('deadline') border-red-400 @else border-slate-200 @enderror">
                                    @error('deadline') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="fundingAmount" class="{{ $label }}">Besar pendanaan</label>
                                    <input id="fundingAmount" type="text" wire:model="fundingAmount" maxlength="100" class="{{ $input }} border-slate-200">
                                    @error('fundingAmount') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="applicationUrl" class="{{ $label }}">Link pendaftaran</label>
                                    <input id="applicationUrl" type="url" wire:model="applicationUrl" maxlength="255" placeholder="https://" class="{{ $input }} @error('applicationUrl') border-red-400 @else border-slate-200 @enderror">
                                    @error('applicationUrl') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        </section>
                        @break

                    @case('jobs')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail Lowongan</h2>
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="companyName" class="{{ $label }}">Perusahaan</label>
                                    <input id="companyName" type="text" wire:model="companyName" maxlength="255" class="{{ $input }} @error('companyName') border-red-400 @else border-slate-200 @enderror">
                                    @error('companyName') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="location" class="{{ $label }}">Lokasi</label>
                                    <input id="location" type="text" wire:model="location" maxlength="255" class="{{ $input }} border-slate-200">
                                    @error('location') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div class="sm:col-span-2">
                                    <label for="applyUrl" class="{{ $label }}">Link melamar</label>
                                    <input id="applyUrl" type="url" wire:model="applyUrl" maxlength="255" placeholder="https://" class="{{ $input }} @error('applyUrl') border-red-400 @else border-slate-200 @enderror">
                                    @error('applyUrl') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="salaryRange" class="{{ $label }}">Kisaran gaji</label>
                                    <input id="salaryRange" type="text" wire:model="salaryRange" maxlength="100" class="{{ $input }} border-slate-200">
                                    @error('salaryRange') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="jobType" class="{{ $label }}">Tipe pekerjaan</label>
                                    <select id="jobType" wire:model="jobType" class="{{ $input }} border-slate-200">
                                        <option value="">— Pilih —</option>
                                        <option value="full_time">Full-time</option>
                                        <option value="part_time">Part-time</option>
                                        <option value="contract">Kontrak</option>
                                        <option value="internship">Magang</option>
                                    </select>
                                    @error('jobType') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        </section>
                        @break

                    @case('resources')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-3">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">File Resource</h2>
                            <input type="file" wire:model="resourceFile" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip"
                                class="block w-full text-sm file:mr-4 file:rounded-lg file:border-0 file:bg-[#0a3768] file:px-4 file:py-2 file:font-semibold file:text-white hover:file:bg-[#06254a]">
                            <div wire:loading wire:target="resourceFile" class="text-sm text-slate-500">Mengunggah...</div>
                            @if($resourceFile)
                                <p class="text-sm text-slate-600">{{ $resourceFile->getClientOriginalName() }} ({{ number_format($resourceFile->getSize() / 1024, 0) }} KB)</p>
                            @endif
                            <p class="text-xs text-slate-500">PDF, Word, Excel, PowerPoint, atau ZIP. Maksimal 10 MB.</p>
                            @error('resourceFile') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </section>
                        @break

                    @case('custom')
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 space-y-5">
                            <h2 class="font-serif text-lg font-bold text-[#10243a]">Detail Tambahan</h2>
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="customName" class="{{ $label }}">Nama tipe</label>
                                    <input id="customName" type="text" wire:model="customName" maxlength="100" placeholder="Seminar Maritim" class="{{ $input }} @error('customName') border-red-400 @else border-slate-200 @enderror">
                                    @error('customName') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label for="customSlug" class="{{ $label }}">Slug tipe</label>
                                    <input id="customSlug" type="text" wire:model="customSlug" maxlength="100" placeholder="seminar-maritim-2026" class="{{ $input }} font-mono text-sm @error('customSlug') border-red-400 @else border-slate-200 @enderror">
                                    @error('customSlug') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>

                            <div class="space-y-3">
                                <span class="{{ $label }}">Field tambahan</span>
                                @foreach($customFields as $i => $row)
                                    <div class="flex gap-2" wire:key="cf-{{ $i }}">
                                        <div class="w-2/5">
                                            <input type="text" wire:model="customFields.{{ $i }}.key" maxlength="50" placeholder="nama_field" aria-label="Nama field {{ $i + 1 }}"
                                                class="{{ $input }} font-mono text-sm @error("customFields.$i.key") border-red-400 @else border-slate-200 @enderror">
                                            @error("customFields.$i.key") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div class="flex-1">
                                            <input type="text" wire:model="customFields.{{ $i }}.value" maxlength="500" placeholder="isi" aria-label="Isi field {{ $i + 1 }}"
                                                class="{{ $input }} @error("customFields.$i.value") border-red-400 @else border-slate-200 @enderror">
                                            @error("customFields.$i.value") <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <button type="button" wire:click="removeField({{ $i }})" aria-label="Hapus field {{ $i + 1 }}" class="px-2 text-slate-400 hover:text-red-600">&times;</button>
                                    </div>
                                @endforeach

                                @if(count($customFields) < 20)
                                    <button type="button" wire:click="addField" class="text-sm font-semibold text-[#1474bd] hover:underline">+ Tambah field</button>
                                @endif
                                @error('customFields') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </section>
                        @break
                @endswitch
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
                        <p class="mt-1 text-xs text-amber-700">Belum ada kategori. <a class="underline" href="{{ route('admin.categories.create') }}" wire:navigate>Buat dulu</a>.</p>
                    @endif
                </div>

                <div>
                    <label for="publishedAt" class="{{ $label }}">Tanggal terbit <span class="font-normal text-slate-400">(opsional)</span></label>
                    <input id="publishedAt" type="datetime-local" wire:model="publishedAt" class="{{ $input }} border-slate-200">
                    @error('publishedAt') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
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
                    <button type="button" wire:click="save('published')" wire:loading.attr="disabled" wire:target="save,thumbnail,resourceFile"
                        class="rounded-lg bg-[#0a3768] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#06254a] transition disabled:opacity-60">
                        <span wire:loading.remove wire:target="save">Terbitkan</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </button>
                    <button type="button" wire:click="save('draft')" wire:loading.attr="disabled" wire:target="save,thumbnail,resourceFile"
                        class="rounded-lg border border-slate-300 px-5 py-2.5 text-sm font-semibold text-[#10243a] hover:bg-slate-50 transition disabled:opacity-60">
                        Simpan sebagai draft
                    </button>
                </div>
            </div>
        </aside>
    </form>
</div>