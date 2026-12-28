<?php

use App\Models\ArticleOrder;
use App\Support\Midtrans;
use App\Support\OrderSync;
use App\Support\PremiumFiles;
use Livewire\Attributes\Locked;
use Livewire\Component;

// Halaman pesanan: /pesanan/{token}. Token acak 48 karakter di link = kunci akses, jadi link tidak boleh dibagikan.
new class extends Component
{
    #[Locked]
    public ArticleOrder $order;

    public function mount(ArticleOrder $order): void
    {
        // Nama parameter di route harus {order:access_token}. Kalau namanya lain (misalnya {article_order:...}),
        // Laravel tidak mengisi $order dan membuat model kosong, bukan 404. Guard ini mengubahnya menjadi 404 yang jelas.
        abort_unless($order->exists, 404);

        $this->order = $order;

        // Saat pembeli kembali dari Midtrans, langsung cek status tanpa menunggu webhook.
        OrderSync::refresh($this->order);
        $this->order->refresh();
    }

    // Dipanggil wire:poll selama pesanan masih menunggu pembayaran.
    public function refreshStatus(): void
    {
        OrderSync::refresh($this->order);
        $this->order->refresh();
    }

    public function render()
    {
        $order = $this->order;

        $files = [];

        if ($order->isPaid() && $order->article_id) {
            $files = array_values(array_filter(PremiumFiles::files($order->article_id), fn ($f) => $f['premium']));
        }

        $article = $order->article_id
            ? \App\Models\Article::whereKey($order->article_id)->first(['id', 'slug'])
            : null;

        return $this->view([
            'files' => $files,
            'articleSlug' => $article?->slug,
            // Link "lanjutkan pembayaran" hanya selama transaksi Midtrans masih berlaku (24 jam).
            'canResume' => $order->status === 'pending' && $order->redirect_url && $order->created_at->gt(now()->subHours(24)),
            'configured' => Midtrans::configured(),
        ])->title('Pesanan ' . $order->code . ' - Nautivance');
    }
};
?>

<div class="mx-auto max-w-2xl px-4 py-12 sm:px-6" @if($order->status === 'pending') wire:poll.5s="refreshStatus" @endif>
    <div class="mb-6">
        <div class="text-xs font-extrabold uppercase tracking-[0.18em] text-amber-500">Pesanan</div>
        <h1 class="mt-2 font-serif text-2xl font-bold text-[#10243a] sm:text-3xl">{{ $order->article_title }}</h1>
    </div>

    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        {{-- Status --}}
        <div @class([
            'px-5 py-4 text-sm font-semibold',
            'bg-emerald-50 text-emerald-700' => $order->status === 'paid',
            'bg-amber-50 text-amber-700' => $order->status === 'pending',
            'bg-red-50 text-red-700' => in_array($order->status, ['failed', 'expired', 'refunded'], true),
        ]) role="status">
            @switch($order->status)
                @case('paid') Pembayaran berhasil. Terima kasih! @break
                @case('pending') Menunggu pembayaran. Halaman ini diperbarui otomatis setelah Anda membayar. @break
                @case('expired') Waktu pembayaran habis. Silakan pesan lagi dari halaman artikel. @break
                @case('refunded') Pesanan ini sudah dikembalikan (refund), sehingga file tidak bisa diunduh lagi. @break
                @default Pembayaran gagal atau dibatalkan. Silakan coba pesan lagi dari halaman artikel.
            @endswitch
        </div>

        <dl class="grid grid-cols-1 gap-x-6 gap-y-3 p-5 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-500">Kode pesanan</dt><dd class="break-all font-mono text-xs font-semibold text-[#10243a]">{{ $order->code }}</dd></div>
            <div><dt class="text-slate-500">Jumlah</dt><dd class="font-semibold text-[#10243a]">{{ \App\Models\ArticleProduct::rupiah($order->amount) }}</dd></div>
            <div><dt class="text-slate-500">Email</dt><dd class="font-semibold text-[#10243a]">{{ $order->maskedEmail() }}</dd></div>
            <div><dt class="text-slate-500">Status</dt><dd class="font-semibold text-[#10243a]">{{ $order->statusLabel() }}</dd></div>
        </dl>

        {{-- Pending: lanjutkan pembayaran --}}
        @if($canResume)
            <div class="border-t border-slate-100 p-5">
                <a href="{{ $order->redirect_url }}" rel="noopener noreferrer" class="inline-block rounded-lg bg-[#d7a72b] px-5 py-3 text-sm font-extrabold text-[#10243a] hover:brightness-95">Lanjutkan pembayaran</a>
            </div>
        @endif

        {{-- Lunas: unduhan --}}
        @if($order->isPaid())
            <div class="space-y-3 border-t border-slate-100 p-5">
                @forelse($files as $f)
                    <a href="{{ route('order.download', [$order->access_token, $f['key']]) }}"
                       class="flex items-center justify-between gap-3 rounded-lg bg-[#0a3768] px-5 py-3 text-sm font-bold text-white hover:bg-[#06254a]">
                        <span>Unduh {{ $f['label'] }}@if($f['ext'] !== '') ({{ strtoupper($f['ext']) }})@endif</span>
                        <span aria-hidden="true"><x-lucide-download class="size-5"/></span>
                    </a>
                @empty
                    <p class="rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-500">File untuk pesanan ini sudah tidak tersedia. Hubungi pengelola situs dan sebutkan kode pesanan di atas.</p>
                @endforelse

                <p class="text-xs text-slate-400">Simpan alamat halaman ini. Siapa pun yang memegang link ini bisa mengunduh file, jadi jangan dibagikan. Link juga dikirim ke email Anda kalau pengiriman email sudah diaktifkan di server.</p>
            </div>
        @endif
    </div>

    @if($articleSlug)
        <p class="mt-6 text-sm"><a href="{{ route('article.show', $articleSlug) }}" wire:navigate class="font-semibold text-[#1474bd] hover:underline">&larr; Kembali ke artikel</a></p>
    @endif
</div>