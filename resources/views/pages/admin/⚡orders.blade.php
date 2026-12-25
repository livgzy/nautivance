<?php

use App\Models\ArticleOrder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::admin')] #[Title('Pesanan')] class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    public function boot(): void
    {
        // Dicek di setiap request Livewire, bukan cuma saat halaman dibuka.
        abort_unless(auth()->check() && auth()->user()->is_admin, 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        // Hanya nilai dari daftar yang diizinkan.
        if (! in_array($this->status, ArticleOrder::STATUSES, true)) {
            $this->status = '';
        }

        $this->resetPage();
    }

    #[Computed]
    public function orders()
    {
        $term = trim($this->search);
        $status = in_array($this->status, ArticleOrder::STATUSES, true) ? $this->status : null;

        return ArticleOrder::query()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%' . addcslashes($term, '\\%_') . '%';
                $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('buyer_email', 'like', $like)->orWhere('article_title', 'like', $like));
            })
            ->latest('id')
            ->paginate(20);
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'paid' => ArticleOrder::where('status', 'paid')->count(),
            'revenue' => (int) ArticleOrder::where('status', 'paid')->sum('amount'),
            'pending' => ArticleOrder::where('status', 'pending')->count(),
        ];
    }

    public function render()
    {
        return $this->view([]);
    }
};
?>

<div class="space-y-6">
    <div>
        <h1 class="font-serif text-2xl font-bold text-[#10243a]">Pesanan</h1>
        <p class="mt-1 text-sm text-slate-500">Riwayat pembelian file. Status diperbarui otomatis oleh Midtrans.</p>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-2xl border border-slate-200 bg-white p-5">
            <p class="text-sm text-slate-500">Pesanan lunas</p>
            <p class="mt-1 text-2xl font-extrabold text-[#10243a]">{{ $this->stats['paid'] }}</p>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5">
            <p class="text-sm text-slate-500">Total penjualan (lunas)</p>
            <p class="mt-1 text-2xl font-extrabold text-[#10243a]">{{ \App\Models\ArticleProduct::rupiah($this->stats['revenue']) }}</p>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5">
            <p class="text-sm text-slate-500">Menunggu pembayaran</p>
            <p class="mt-1 text-2xl font-extrabold text-[#10243a]">{{ $this->stats['pending'] }}</p>
        </div>
    </div>

    <div class="flex flex-col gap-3 sm:flex-row">
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Cari kode, email, atau judul..." aria-label="Cari pesanan"
               class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:border-[#1474bd] focus:outline-none focus:ring-2 focus:ring-[#1474bd]/20">
        <select wire:model.live="status" aria-label="Filter status" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
            <option value="">Semua status</option>
            @foreach(\App\Models\ArticleOrder::STATUS_LABELS as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>
    </div>

    <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
        <table class="w-full min-w-[40rem] text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3 font-semibold">Waktu</th>
                    <th class="px-4 py-3 font-semibold">Artikel</th>
                    <th class="px-4 py-3 font-semibold">Pembeli</th>
                    <th class="px-4 py-3 text-right font-semibold">Jumlah</th>
                    <th class="px-4 py-3 font-semibold">Status</th>
                    <th class="px-4 py-3 text-right font-semibold">Unduh</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($this->orders as $o)
                    <tr wire:key="ord-{{ $o->id }}">
                        <td class="whitespace-nowrap px-4 py-3 text-slate-500">{{ $o->created_at->format('d M Y H:i') }}</td>
                        <td class="max-w-[16rem] px-4 py-3">
                            <p class="truncate font-semibold text-[#10243a]">{{ $o->article_title }}</p>
                            <p class="truncate font-mono text-xs text-slate-400">{{ $o->code }}</p>
                        </td>
                        <td class="px-4 py-3 text-slate-600">{{ $o->buyer_email }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold">{{ \App\Models\ArticleProduct::rupiah($o->amount) }}</td>
                        <td class="px-4 py-3">
                            <span @class([
                                'rounded-full px-2.5 py-1 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700' => $o->status === 'paid',
                                'bg-amber-50 text-amber-700' => $o->status === 'pending',
                                'bg-red-50 text-red-700' => in_array($o->status, ['failed', 'expired', 'refunded'], true),
                            ])>{{ $o->statusLabel() }}</span>
                        </td>
                        <td class="px-4 py-3 text-right text-slate-500">{{ $o->download_count }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">Belum ada pesanan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->orders->links() }}
</div>