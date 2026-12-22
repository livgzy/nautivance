<?php

use App\Models\ChatbotNode;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    private const MAX_MESSAGES = 40;

    // Semua state dikunci: browser tidak bisa memalsukan posisi percakapan atau isi pesan.
    #[Locked]
    public bool $started = false;

    #[Locked]
    public ?int $currentId = null;

    // Daftar pesan: ['from' => 'bot'|'user', 'text' => string]
    #[Locked]
    public array $messages = [];

    // Dipanggil saat ikon pertama kali dibuka, jadi halaman biasa tidak menambah query apa pun.
    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->started = true;
        $root = ChatbotNode::root();

        if (! $root) {
            $this->messages = [['from' => 'bot', 'text' => 'Asisten belum disiapkan. Silakan coba lagi nanti.']];

            return;
        }

        $this->currentId = $root->id;
        $this->messages = [['from' => 'bot', 'text' => trim((string) $root->answer) ?: ChatbotNode::DEFAULT_GREETING]];
    }

    public function choose(int $id): void
    {
        if (! $this->started || $this->currentId === null || $this->throttled()) {
            return;
        }

        $node = ChatbotNode::find($id);
        $root = ChatbotNode::root();

        // Hanya anak dari posisi sekarang yang boleh dipilih, dan hanya yang tampil ke pengunjung
        // (punya jawaban atau punya sub-pilihan yang tampil). Selain itu (misalnya admin baru
        // menghapus pilihannya, jawabannya dikosongkan, atau tab lama) kembali ke menu utama.
        if (
            ! $node
            || ! $root
            || (int) $node->parent_id !== $this->currentId
            || ! isset(ChatbotNode::visibleIds($root->id)[(int) $node->id])
        ) {
            $this->goRoot('Pilihan itu sudah tidak tersedia. Silakan pilih lagi:');

            return;
        }

        $this->push('user', $node->label);

        // Jawaban kosong hanya mungkin pada pilihan pengelompokan yang punya sub-pilihan tampil.
        $this->push('bot', trim((string) $node->answer) ?: 'Silakan pilih salah satu:');
        $this->currentId = $node->id;
    }

    public function home(): void
    {
        if (! $this->started || $this->throttled()) {
            return;
        }

        $this->push('user', 'Menu utama');
        $this->goRoot('Silakan pilih topik:');
    }

    public function back(): void
    {
        if (! $this->started || $this->currentId === null || $this->throttled()) {
            return;
        }

        $current = ChatbotNode::find($this->currentId);

        if (! $current || $current->parent_id === null) {
            $this->goRoot('Silakan pilih topik:');

            return;
        }

        $parent = ChatbotNode::find($current->parent_id);

        if (! $parent) {
            $this->goRoot('Silakan pilih topik:');

            return;
        }

        $this->push('user', 'Kembali');
        $this->push('bot', $parent->parent_id === null ? 'Silakan pilih topik:' : 'Kembali ke "' . $parent->label . '". Silakan pilih salah satu:');
        $this->currentId = $parent->id;
    }

    public function restart(): void
    {
        $this->started = false;
        $this->currentId = null;
        $this->messages = [];
        $this->start();
    }

    #[Computed]
    public function options(): array
    {
        $root = $this->currentId === null ? null : ChatbotNode::root();

        if (! $root) {
            return [];
        }

        // Pilihan tanpa jawaban (dan tanpa sub-pilihan yang tampil) tidak ditampilkan.
        $visible = ChatbotNode::visibleIds($root->id);

        return ChatbotNode::where('parent_id', $this->currentId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'label'])
            ->filter(fn ($n) => isset($visible[(int) $n->id]))
            ->map(fn ($n) => ['id' => $n->id, 'label' => $n->label])
            ->values()
            ->all();
    }

    // Tombol "Kembali" hanya tampil kalau posisi sekarang bukan akar.
    #[Computed]
    public function canGoBack(): bool
    {
        if ($this->currentId === null) {
            return false;
        }

        $current = ChatbotNode::find($this->currentId);

        return $current !== null && $current->parent_id !== null;
    }

    private function goRoot(string $botText): void
    {
        $root = ChatbotNode::root();

        $this->push('bot', $botText);
        $this->currentId = $root?->id;
    }

    private function push(string $from, string $text): void
    {
        $this->messages[] = ['from' => $from, 'text' => $text];
        $this->messages = array_slice($this->messages, -self::MAX_MESSAGES);
    }

    // 60 klik per menit per alamat IP.
    private function throttled(): bool
    {
        $key = 'chatbot|' . request()->ip();

        if (RateLimiter::tooManyAttempts($key, 60)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }
};
?>

<div
    x-data="{ open: false }"
    x-init="$wire.$watch('messages', () => $nextTick(() => { const el = $refs.scroll; if (el) el.scrollTop = el.scrollHeight; }))"
    @keydown.escape.window="open = false"
    class="fixed bottom-4 right-4 z-50 flex flex-col items-end gap-3 sm:bottom-6 sm:right-6 print:hidden"
>
    {{-- Widget chat --}}
    <section
        id="chatbot-panel"
        x-cloak
        x-show="open"
        x-transition.origin.bottom.right
        role="dialog"
        aria-label="Asisten Nautivance"
        class="flex h-[min(34rem,calc(100dvh-6.5rem))] w-[calc(100vw-2rem)] max-w-sm flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl"
    >
        <header class="flex items-center gap-3 bg-[#06254a] px-4 py-3 text-white">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-[#d7a72b] font-serif text-base font-bold text-[#10243a]" aria-hidden="true">N</span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-bold">Asisten Nautivance</p>
                <p class="truncate text-xs text-slate-300">Pilih topik, saya jawab</p>
            </div>
            <button type="button" wire:click="restart" wire:loading.attr="disabled" title="Mulai ulang" aria-label="Mulai ulang percakapan" class="rounded-lg p-2 text-slate-300 hover:bg-white/10 hover:text-white">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
            </button>
            <button type="button" @click="open = false" aria-label="Tutup chat" class="rounded-lg p-2 text-slate-300 hover:bg-white/10 hover:text-white">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </header>

        <div x-ref="scroll" class="flex-1 space-y-3 overflow-y-auto bg-slate-50 px-4 py-4" aria-live="polite">
            @foreach($messages as $i => $m)
                <div wire:key="msg-{{ $i }}-{{ $m['from'] }}" @class(['flex', 'justify-end' => $m['from'] === 'user'])>
                    @if($m['from'] === 'user')
                        <p class="max-w-[85%] whitespace-pre-line break-words rounded-2xl rounded-br-sm bg-[#0a3768] px-3.5 py-2 text-sm text-white">{{ $m['text'] }}</p>
                    @else
                        <p class="max-w-[90%] whitespace-pre-line break-words rounded-2xl rounded-bl-sm border border-slate-200 bg-white px-3.5 py-2 text-sm leading-relaxed text-[#10243a]">{!! \App\Models\ChatbotNode::linkify($m['text']) !!}</p>
                    @endif
                </div>
            @endforeach

            <div wire:loading wire:target="choose,home,back,restart,start" class="flex">
                <p class="rounded-2xl rounded-bl-sm border border-slate-200 bg-white px-3.5 py-2 text-sm text-slate-400" aria-label="Sedang mengetik">&bull; &bull; &bull;</p>
            </div>
        </div>

        <footer class="border-t border-slate-200 bg-white px-3 py-3">
            @if($started && $currentId !== null)
                <div class="flex max-h-40 flex-wrap gap-2 overflow-y-auto">
                    @foreach($this->options as $opt)
                        <button
                            type="button"
                            wire:key="opt-{{ $currentId }}-{{ $opt['id'] }}"
                            wire:click="choose({{ $opt['id'] }})"
                            wire:loading.attr="disabled"
                            wire:target="choose,home,back,restart"
                            class="rounded-full border border-[#0a3768]/30 bg-white px-3.5 py-1.5 text-left text-sm font-semibold text-[#0a3768] transition hover:bg-[#0a3768] hover:text-white disabled:opacity-50"
                        >{{ $opt['label'] }}</button>
                    @endforeach

                    @if($this->canGoBack)
                        <button type="button" wire:click="back" wire:loading.attr="disabled" wire:target="choose,home,back,restart" class="rounded-full border border-slate-300 bg-slate-100 px-3.5 py-1.5 text-sm font-semibold text-slate-600 hover:bg-slate-200 disabled:opacity-50">&larr; Kembali</button>
                        <button type="button" wire:click="home" wire:loading.attr="disabled" wire:target="choose,home,back,restart" class="rounded-full border border-slate-300 bg-slate-100 px-3.5 py-1.5 text-sm font-semibold text-slate-600 hover:bg-slate-200 disabled:opacity-50">Menu utama</button>
                    @endif
                </div>

                @if(count($this->options) === 0 && ! $this->canGoBack)
                    <p class="text-center text-xs text-slate-400">Belum ada pilihan topik.</p>
                @endif
            @elseif($started)
                <p class="text-center text-xs text-slate-400">Asisten belum tersedia.</p>
            @endif
        </footer>
    </section>

    {{-- Ikon melayang --}}
    <button
        type="button"
        @click="open = !open; if (open && !$wire.started) $wire.start()"
        :aria-expanded="open.toString()"
        aria-controls="chatbot-panel"
        :aria-label="open ? 'Tutup chat' : 'Buka chat asisten'"
        class="flex size-14 items-center justify-center rounded-full bg-[#06254a] text-white shadow-lg ring-2 ring-[#d7a72b] transition hover:scale-105 hover:bg-[#0a3768] focus:outline-none focus-visible:ring-4"
    >
        <svg x-show="!open" class="size-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        <svg x-cloak x-show="open" class="size-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
    </button>
</div>