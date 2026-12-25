<?php

use App\Models\Article;
use App\Models\ArticleOrder;
use App\Models\ArticleProduct;
use App\Support\Midtrans;
use App\Support\PremiumFiles;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

// Kotak "beli file" di halaman detail artikel. Tidak menampilkan apa pun kalau artikel gratis.
// Pasang: <livewire:buy-file :article-id="$article->id" />
new class extends Component
{
    #[Locked]
    public int $articleId = 0;

    public string $email = '';

    public function mount(int $articleId): void
    {
        $this->articleId = $articleId;
    }

    // Data tawaran: null = artikel gratis / belum ada file premium / belum terbit.
    #[Computed]
    public function offer(): ?array
    {
        $product = ArticleProduct::where('article_id', $this->articleId)->first();

        if (! $product || (int) $product->price < 1) {
            return null;
        }

        $article = Article::find($this->articleId, ['id', 'status']);

        if (! $article || ($article->status !== 'published' && ! auth()->user()?->is_admin)) {
            return null;
        }

        $files = array_values(array_filter(PremiumFiles::files($this->articleId), fn ($f) => $f['premium']));

        if ($files === []) {
            return null;
        }

        return [
            'price' => (int) $product->price,
            'range' => str_replace(',', ', ', (string) (\App\Support\PdfPreview::normalize((string) $product->preview_range) ?? '')),
            'files' => $files,
            'slug' => Article::whereKey($this->articleId)->value('slug'),
        ];
    }

    public function buy(): void
    {
        // 5 percobaan per menit per IP: mencegah pesanan palsu menumpuk dan penyalahgunaan API Midtrans.
        $limitKey = 'buy-file|' . request()->ip();

        if (RateLimiter::tooManyAttempts($limitKey, 5)) {
            $this->addError('email', 'Terlalu banyak percobaan. Coba lagi sebentar lagi.');

            return;
        }

        RateLimiter::hit($limitKey, 60);

        $this->email = Str::lower(trim($this->email));

        $this->validate(
            ['email' => ['required', 'email:rfc', 'max:255']],
            ['email.required' => 'Email wajib diisi.', 'email.email' => 'Format email tidak valid.'],
        );

        $offer = $this->offer;

        if (! $offer) {
            $this->addError('email', 'File ini sedang tidak dijual.');

            return;
        }

        if (! Midtrans::configured()) {
            $this->addError('email', 'Pembayaran belum dikonfigurasi. Hubungi pengelola situs.');

            return;
        }

        $article = Article::find($this->articleId, ['id', 'title']);

        // Pesanan pending yang sama (email + artikel) dipakai ulang supaya tidak menumpuk.
        $existing = ArticleOrder::where('article_id', $this->articleId)
            ->where('buyer_email', $this->email)
            ->where('status', 'pending')
            ->where('amount', $offer['price'])
            ->whereNotNull('redirect_url')
            ->where('created_at', '>=', now()->subHour())
            ->latest('id')
            ->first();

        if ($existing) {
            $this->redirect($existing->redirect_url);

            return;
        }

        // Harga SELALU dari database, bukan dari browser.
        $order = ArticleOrder::create([
            'code' => 'NAU-' . strtoupper((string) Str::ulid()),
            'access_token' => Str::random(48),
            'article_id' => $article->id,
            'article_title' => $article->title,
            'buyer_email' => $this->email,
            'amount' => $offer['price'],
            'status' => 'pending',
        ]);

        try {
            $snap = Midtrans::createSnap($order, $article->title, route('order.show', $order->access_token));
        } catch (\Throwable $e) {
            report($e);
            $order->update(['status' => 'failed']);
            $this->addError('email', 'Gagal menghubungi layanan pembayaran. Coba lagi sebentar lagi.');

            return;
        }

        $order->update(['snap_token' => $snap['token'], 'redirect_url' => $snap['redirect_url']]);

        $this->redirect($snap['redirect_url']);
    }
};
?>

<div>
    @if($this->offer)
        @php($offer = $this->offer)

        <section class="mb-8 overflow-hidden rounded-2xl border-2 border-[#d7a72b] bg-white" aria-labelledby="premium-title">
            <div class="flex items-center gap-3 bg-[#06254a] px-5 py-3 text-white">
                <svg class="size-5 shrink-0 text-[#d7a72b]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                <h2 id="premium-title" class="font-serif text-lg font-bold">Dokumen premium</h2>
            </div>

            <div class="space-y-4 p-5">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="text-sm text-slate-600">
                        @foreach($offer['files'] as $f)
                            <span class="mr-2 inline-block rounded bg-slate-100 px-2 py-0.5 font-semibold text-[#0a3768]">{{ $f['label'] }}@if($f['ext'] !== '') ({{ strtoupper($f['ext']) }})@endif</span>
                        @endforeach
                    </p>
                    <p class="text-2xl font-extrabold text-[#10243a]">{{ \App\Models\ArticleProduct::rupiah($offer['price']) }}</p>
                </div>

                <p class="text-sm text-slate-500">Sekali bayar, file lengkap bisa diunduh kapan saja lewat link pesanan Anda.</p>

                @php($previews = array_values(array_filter($offer['files'], fn ($f) => $f['has_preview'])))
                @if($previews !== [])
                    <div class="flex flex-wrap gap-2">
                        @foreach($previews as $f)
                            <a href="{{ route('premium.preview', [$offer['slug'], $f['key']]) }}" target="_blank" rel="noopener"
                               class="inline-flex items-center gap-2 rounded-lg border border-[#0a3768]/30 px-4 py-2 text-sm font-bold text-[#0a3768] hover:bg-slate-50">
                                Lihat pratinjau (hlm. {{ $offer['range'] }})@if(count($previews) > 1): {{ $f['label'] }}@endif
                            </a>
                        @endforeach
                    </div>
                @endif

                <form wire:submit="buy" class="space-y-2 border-t border-slate-100 pt-4">
                    <label for="buy-email" class="block text-sm font-semibold text-slate-700">Email untuk menerima link unduhan</label>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <input id="buy-email" type="email" wire:model="email" autocomplete="email" maxlength="255" placeholder="nama@email.com" required
                               class="min-w-0 flex-1 rounded-lg border px-3 py-2.5 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20 @error('email') border-red-400 @else border-slate-300 @enderror">
                        <button type="submit" wire:loading.attr="disabled" wire:target="buy"
                                class="rounded-lg bg-[#d7a72b] px-6 py-2.5 text-sm font-extrabold text-[#10243a] transition hover:brightness-95 disabled:opacity-60">
                            <span wire:loading.remove wire:target="buy">Beli {{ \App\Models\ArticleProduct::rupiah($offer['price']) }}</span>
                            <span wire:loading wire:target="buy">Mengarahkan ke pembayaran...</span>
                        </button>
                    </div>
                    @error('email') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                </form>
            </div>
        </section>
    @endif
</div>