<?php

use App\Models\ChatbotNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Chatbot')] class extends Component
{
    // Pilihan yang sedang dibuka. Kosong = menu utama (akar). Selalu divalidasi ulang ke database.
    #[Url(as: 'node')]
    public ?int $nodeId = null;

    public string $label = '';
    public string $answer = '';
    public string $newLabel = '';

    public string $flash = '';
    public string $flashType = 'success';

    // Dicek di SETIAP request Livewire, bukan cuma saat halaman dibuka.
    public function boot(): void
    {
        $this->authorizeAdmin();
    }

    public function mount(): void
    {
        ChatbotNode::ensureRoot();
        $this->loadForm();
    }

    #[Computed]
    public function current(): ChatbotNode
    {
        $node = $this->nodeId ? ChatbotNode::find($this->nodeId) : null;

        return $node ?? ChatbotNode::ensureRoot();
    }

    #[Computed]
    public function children()
    {
        return ChatbotNode::where('parent_id', $this->current->id)
            ->withCount('children')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    // ID pilihan yang tampil ke pengunjung (punya jawaban, atau punya sub-pilihan yang tampil).
    #[Computed]
    public function visible(): array
    {
        return ChatbotNode::visibleIds(ChatbotNode::ensureRoot()->id);
    }

    // Jalur dari menu utama sampai pilihan yang sedang dibuka.
    #[Computed]
    public function trail(): array
    {
        $trail = [];
        $node = $this->current;
        $guard = 0;

        while ($node && $guard++ < 20) {
            array_unshift($trail, [
                'id' => $node->id,
                'label' => $node->isRoot() ? 'Menu utama' : $node->label,
                'root' => $node->isRoot(),
            ]);

            $node = $node->parent_id ? ChatbotNode::find($node->parent_id) : null;
        }

        return $trail;
    }

    #[Computed]
    public function totalNodes(): int
    {
        return ChatbotNode::whereNotNull('parent_id')->count();
    }

    public function select(int $id): void
    {
        $this->authorizeAdmin();

        $node = ChatbotNode::findOrFail($id);

        $this->nodeId = $node->isRoot() ? null : $node->id;
        $this->newLabel = '';
        $this->flash = '';
        $this->resetValidation();
        $this->refreshData();
        $this->loadForm();
    }

    public function save(): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $node = $this->current;
        $this->answer = $this->clean($this->answer, true);

        if ($node->isRoot()) {
            $this->validate([
                'answer' => ['required', 'string', 'max:2000'],
            ], [], ['answer' => 'sapaan']);

            $node->update(['answer' => $this->answer]);
        } else {
            $this->label = $this->clean($this->label);

            $this->validate([
                'label' => ['required', 'string', 'max:100'],
                'answer' => ['nullable', 'string', 'max:2000'],
            ], [], ['label' => 'teks pilihan', 'answer' => 'jawaban']);

            $node->update([
                'label' => $this->label,
                'answer' => $this->answer === '' ? null : $this->answer,
            ]);
        }

        Log::info('admin.chatbot.updated', ['admin_id' => auth()->id(), 'node_id' => $node->id]);

        $this->refreshData();
        $this->notify('Perubahan disimpan.');
    }

    public function addChild(): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $this->newLabel = $this->clean($this->newLabel);

        $this->validate([
            'newLabel' => ['required', 'string', 'max:100'],
        ], [], ['newLabel' => 'teks pilihan']);

        $parent = $this->current;

        $child = ChatbotNode::create([
            'parent_id' => $parent->id,
            'label' => $this->newLabel,
            'answer' => null,
            'sort_order' => (int) ChatbotNode::where('parent_id', $parent->id)->max('sort_order') + 1,
        ]);

        Log::info('admin.chatbot.created', ['admin_id' => auth()->id(), 'node_id' => $child->id]);

        $this->newLabel = '';
        $this->refreshData();
        $this->notify('Pilihan ditambahkan. Klik "Buka" untuk menulis jawabannya.');
    }

    public function delete(int $id): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $node = ChatbotNode::findOrFail($id);

        if ($node->isRoot()) {
            $this->notify('Menu utama tidak bisa dihapus.', 'error');

            return;
        }

        // Kalau halaman yang sedang dibuka ikut terhapus (ada di dalam pilihan ini), pindah ke induknya.
        $deletedIds = collect($this->trail)->pluck('id')->all();
        $parentId = $node->parent_id;

        // Anak-anaknya ikut terhapus lewat cascade di database.
        $node->delete();

        if (in_array($node->id, $deletedIds, true)) {
            $parent = $parentId ? ChatbotNode::find($parentId) : null;
            $this->nodeId = $parent && ! $parent->isRoot() ? $parent->id : null;
            $this->loadForm();
        }

        Log::info('admin.chatbot.deleted', ['admin_id' => auth()->id(), 'node_id' => $id]);

        $this->refreshData();
        $this->notify('Pilihan dihapus.');
    }

    // Dipanggil wire:sort setelah admin menyeret satu baris. $item = id pilihan, $position = urutan baru (mulai 0).
    public function handleSort($item, $position): void
    {
        if (! $this->allowMutation()) {
            return;
        }

        $ids = ChatbotNode::where('parent_id', $this->current->id)
            ->orderBy('sort_order')->orderBy('id')
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $item = (int) $item;

        // Hanya pilihan yang memang anak dari halaman ini yang boleh dipindah.
        if (! in_array($item, $ids, true)) {
            return;
        }

        $ids = array_values(array_diff($ids, [$item]));
        array_splice($ids, max(0, min((int) $position, count($ids))), 0, [$item]);

        DB::transaction(function () use ($ids) {
            foreach ($ids as $i => $id) {
                ChatbotNode::whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });

        $this->refreshData();
    }

    private function loadForm(): void
    {
        $node = $this->current;

        // Menu utama tidak punya teks pilihan; yang diedit hanya sapaannya.
        $this->label = $node->isRoot() ? '' : $node->label;
        $this->answer = (string) $node->answer;
    }

    // Hapus cache computed supaya daftar dan jalur membaca data terbaru.
    private function refreshData(): void
    {
        unset($this->current, $this->children, $this->trail, $this->totalNodes, $this->visible);
    }

    // Buang karakter kontrol (kecuali baris baru), samakan baris baru, lalu trim.
    private function clean(string $value, bool $multiline = false): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[^\P{C}\n]+/u', '', $value) ?? '';

        if (! $multiline) {
            $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        }

        return trim($value);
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

    // Otorisasi + pembatasan laju untuk aksi yang mengubah data (30 aksi/menit/admin).
    private function allowMutation(): bool
    {
        $this->authorizeAdmin();

        $key = 'admin-chatbot-mutate|' . auth()->id();

        if (RateLimiter::tooManyAttempts($key, 30)) {
            $this->notify('Terlalu banyak aksi. Coba lagi sebentar lagi.', 'error');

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

<div class="space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="font-serif text-2xl font-bold text-[#10243a]">Chatbot</h1>
            <p class="mt-1 text-sm text-slate-500">Atur sapaan, pilihan, dan jawaban bot. Pengunjung memilih tombol, bot menjawab sesuai isi di sini. Total {{ $this->totalNodes }} pilihan.</p>
        </div>
    </div>

    @if($flash !== '')
        <div role="status" @class([
            'rounded-lg border px-4 py-3 text-sm',
            'border-emerald-200 bg-emerald-50 text-emerald-700' => $flashType === 'success',
            'border-red-200 bg-red-50 text-red-700' => $flashType !== 'success',
        ])>{{ $flash }}</div>
    @endif

    {{-- Jalur --}}
    <nav aria-label="Posisi" class="flex flex-wrap items-center gap-1.5 text-sm">
        @foreach($this->trail as $step)
            @if(! $loop->first)<span class="text-slate-400" aria-hidden="true">&rsaquo;</span>@endif

            @if($loop->last)
                <span class="rounded-md bg-[#0a3768] px-2.5 py-1 font-semibold text-white" aria-current="page">{{ $step['label'] }}</span>
            @else
                <button type="button" wire:click="select({{ $step['id'] }})" class="rounded-md px-2.5 py-1 font-semibold text-[#1474bd] hover:bg-slate-200">{{ $step['label'] }}</button>
            @endif
        @endforeach
    </nav>

    <div class="grid gap-6 lg:grid-cols-2">
        {{-- Editor jawaban --}}
        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 class="font-serif text-lg font-bold text-[#10243a]">
                {{ $this->current->isRoot() ? 'Sapaan pembuka' : 'Jawaban bot' }}
            </h2>

            <form wire:submit="save" class="space-y-4">
                @unless($this->current->isRoot())
                    <div>
                        <label for="cb-label" class="mb-1 block text-sm font-semibold text-slate-700">Teks pilihan (tombol)</label>
                        <input id="cb-label" type="text" wire:model="label" maxlength="100" class="w-full rounded-lg border px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 @error('label') border-red-400 @else border-slate-200 @enderror">
                        @error('label') <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endunless

                <div>
                    <label for="cb-answer" class="mb-1 block text-sm font-semibold text-slate-700">
                        {{ $this->current->isRoot() ? 'Sapaan yang tampil pertama kali' : 'Jawaban yang tampil setelah tombol dipilih' }}
                    </label>
                    <textarea id="cb-answer" wire:model="answer" rows="7" maxlength="2000" class="w-full rounded-lg border px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 @error('answer') border-red-400 @else border-slate-200 @enderror"></textarea>
                    @error('answer') <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-slate-400">Pilihan yang jawabannya kosong tidak tampil ke pengunjung. Maksimal 2000 karakter. URL yang diawali https:// atau path situs seperti /category/career otomatis menjadi link yang bisa diklik.</p>
                </div>

                <button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-lg bg-[#06254a] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#0a3768] disabled:opacity-50">
                    <span wire:loading.remove wire:target="save">Simpan perubahan</span>
                    <span wire:loading wire:target="save">Menyimpan...</span>
                </button>
            </form>
        </section>

        {{-- Daftar pilihan di bawah halaman ini --}}
        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
            <div>
                <h2 class="font-serif text-lg font-bold text-[#10243a]">
                    Pilihan di bawah {{ $this->current->isRoot() ? 'menu utama' : '"' . $this->current->label . '"' }}
                </h2>
                <p class="mt-1 text-xs text-slate-400">Seret pegangan &#8942;&#8942; untuk mengubah urutan tombol. Urutan tersimpan otomatis.</p>
            </div>

            @if($this->children->isEmpty())
                <p class="rounded-lg border border-dashed border-slate-300 px-4 py-6 text-center text-sm text-slate-400">Belum ada pilihan. Tambahkan di bawah.</p>
            @else
                <ul wire:sort="handleSort" class="space-y-2">
                    @foreach($this->children as $child)
                        <li wire:key="cb-{{ $child->id }}" wire:sort:item="{{ $child->id }}" class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-2 py-2">
                            <span wire:sort:handle class="flex size-8 shrink-0 cursor-grab touch-none items-center justify-center rounded text-slate-400 hover:bg-slate-100 active:cursor-grabbing" title="Seret untuk mengurutkan" aria-label="Seret untuk mengurutkan {{ $child->label }}">&#8942;&#8942;</span>

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-[#10243a]">{{ $child->label }}</p>
                                <p class="text-xs text-slate-400">
                                    @if($child->children_count > 0){{ $child->children_count }} sub-pilihan @endif
                                    @unless(isset($this->visible[$child->id]))<span class="text-amber-600">Belum ada jawaban, tidak tampil ke pengunjung</span>@endunless
                                </p>
                            </div>

                            <button type="button" wire:click="select({{ $child->id }})" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-[#1474bd] hover:bg-slate-50">Buka</button>
                            <button type="button" wire:click="delete({{ $child->id }})" wire:confirm="Hapus pilihan &quot;{{ $child->label }}&quot; beserta semua sub-pilihannya?" aria-label="Hapus {{ $child->label }}" class="rounded-lg px-2 py-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600">&times;</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            <form wire:submit="addChild" class="border-t border-slate-100 pt-4">
                <label for="cb-new" class="mb-1 block text-sm font-semibold text-slate-700">Tambah pilihan baru</label>
                <div class="flex gap-2">
                    <input id="cb-new" type="text" wire:model="newLabel" maxlength="100" placeholder="Contoh: Cara mendaftar" class="min-w-0 flex-1 rounded-lg border px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 @error('newLabel') border-red-400 @else border-slate-200 @enderror">
                    <button type="submit" wire:loading.attr="disabled" wire:target="addChild" class="shrink-0 rounded-lg bg-[#d7a72b] px-4 py-2 text-sm font-semibold text-[#10243a] hover:brightness-95 disabled:opacity-50">Tambah</button>
                </div>
                @error('newLabel') <p role="alert" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </form>
        </section>
    </div>
</div>