<?php

use App\Models\Article;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $articleId = 0;

    #[Locked]
    public string $fileKey = '';

    // 'admin' = file penuh untuk admin; 'public' = pratinjau gratis untuk pengunjung.
    #[Locked]
    public string $mode = 'admin';

    #[Locked]
    public string $label = 'Lihat isi PDF';

    #[Locked]
    public string $frameTitle = 'Dokumen PDF';

    // sm | md | lg. Nilai lain jatuh ke md. Dipilih dari daftar tetap, bukan kelas bebas.
    #[Locked]
    public string $size = 'md';

    #[Locked]
    public bool $startOpen = false;

    public function mount(
        int $articleId,
        string $fileKey,
        string $mode = 'admin',
        string $label = 'Lihat isi PDF',
        string $frameTitle = 'Dokumen PDF',
        string $size = 'md',
        bool $startOpen = false,
    ): void {
        $this->articleId = $articleId;
        $this->fileKey = $fileKey;
        $this->mode = $mode;
        $this->label = $label;
        $this->frameTitle = $frameTitle;
        $this->size = $size;
        $this->startOpen = $startOpen;
    }

    // null = tidak ada yang ditampilkan. Diperiksa ulang di setiap render.
    #[Computed]
    public function viewer(): ?array
    {
        if ($this->articleId < 1 || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $this->fileKey)) {
            return null;
        }

        $article = Article::query()->select(['id', 'slug', 'status'])->find($this->articleId);

        if (! $article) {
            return null;
        }

        $isAdmin = (bool) auth()->user()?->is_admin;

        if ($this->mode === 'admin') {
            if (! $isAdmin || ! Route::has('admin.articles.file')) {
                return null;
            }

            $file = PremiumFiles::locate($article->id, $this->fileKey);

            if ($file === null || strtolower(pathinfo($file['path'], PATHINFO_EXTENSION)) !== 'pdf') {
                return null;
            }

            $url = route('admin.articles.file', [$article, $this->fileKey]);
        } elseif ($this->mode === 'public') {
            if (! Route::has('premium.preview') || ($article->status !== 'published' && ! $isAdmin)) {
                return null;
            }

            if (PremiumFiles::previewFor($article->id, $this->fileKey) === null) {
                return null;
            }

            $url = route('premium.preview', ['article' => $article->slug, 'key' => $this->fileKey]);
        } else {
            return null;
        }

        return [
            'url' => $url,
            'height' => [
                'sm' => 'h-[45vh] lg:h-[50vh]',
                'md' => 'h-[60vh] lg:h-[70vh]',
                'lg' => 'h-[70vh] lg:h-[85vh]',
            ][$this->size] ?? 'h-[60vh] lg:h-[70vh]',
        ];
    }
};
?>

<div>
    @if($this->viewer)
        @php($viewer = $this->viewer)

        {{-- "wide" mengikuti breakpoint md (768px) dan ikut berubah saat layar diputar atau jendela diubah ukurannya. --}}
        <div
            x-data="{ open: @js($startOpen), wide: window.matchMedia('(min-width: 768px)').matches }"
            x-init="const mq = window.matchMedia('(min-width: 768px)'); mq.addEventListener('change', (e) => wide = e.matches)"
            class="mb-2 min-w-0"
        >
            {{-- HP: browser HP tidak menampilkan PDF di dalam iframe dengan baik, jadi cukup satu tombol besar yang membuka PDF di tab baru. --}}
            <a href="{{ $viewer['url'] }}" target="_blank" rel="noopener" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-4 text-sm font-semibold text-[#1474bd] hover:bg-slate-50 md:hidden">
                Buka PDF di tab baru
                <x-lucide-move-up-right class="size-4 shrink-0" aria-hidden="true"/>
            </a>

            {{-- Tablet dan desktop: tombol buka/tutup pratinjau di dalam halaman. --}}
            <div class="hidden flex-wrap items-center gap-x-4 gap-y-1 md:flex">
                <button type="button" @click="open = !open" :aria-expanded="open" class="text-sm font-semibold text-[#1474bd] hover:underline">
                    <span x-show="!open">{{ $label }}</span>
                    <span x-show="open" x-cloak>Tutup pratinjau</span>
                </button>
                <a href="{{ $viewer['url'] }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 hover:underline">
                    Buka di tab baru
                    <x-lucide-move-up-right class="size-3 shrink-0" aria-hidden="true"/>
                </a>
            </div>

            {{-- wire:ignore: iframe tidak dimuat ulang saat halaman induk diperbarui. --}}
            <div wire:ignore>
                {{-- Dimuat hanya saat dibuka dan hanya di layar lebar: file tidak diunduh sebelum dibutuhkan, dan tidak di HP. --}}
                <template x-if="open && wide">
                    <iframe src="{{ $viewer['url'] }}#view=FitH" title="{{ $frameTitle }}" class="mt-3 {{ $viewer['height'] }} min-h-80 w-full max-w-full rounded-lg border border-slate-200 bg-white"></iframe>
                </template>
            </div>
        </div>
    @endif
</div>