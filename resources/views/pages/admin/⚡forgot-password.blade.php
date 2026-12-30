<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::guest')] #[Title('Lupa Password — Nautivance')] class extends Component
{
    public string $email = '';

    public bool $sent = false;

    // Masa berlaku tautan dibaca dari config/auth.php supaya teks di halaman selalu cocok.
    #[Computed]
    public function expireMinutes(): int
    {
        return (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
    }

    #[Computed]
    public function loginUrl(): string
    {
        return Route::has('login')
            ? route('login')
            : (Route::has('admin.login') ? route('admin.login') : url('/admin/login'));
    }

    public function send(): void
    {
        $this->email = trim($this->email);

        $this->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        // Batas per IP dan per alamat email. Dihitung untuk SETIAP permintaan, akunnya ada atau
        // tidak, jadi batas ini tidak membocorkan apa pun soal akun.
        $limits = [
            ['forgot-ip|'.request()->ip(), 5],
            ['forgot-email|'.sha1(Str::lower($this->email)), 3],
        ];

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages([
                    'email' => 'Terlalu banyak permintaan. Coba lagi dalam '.ceil(RateLimiter::availableIn($key) / 60).' menit.',
                ]);
            }
        }

        foreach ($limits as [$key]) {
            RateLimiter::hit($key, 900);
        }

        // Hanya akun admin yang dilayani: email non-admin diperlakukan seperti tidak terdaftar.
        // Pengiriman email ditunda sampai respons terkirim (defer), jadi waktu respons sama
        // untuk email terdaftar maupun tidak, dan halaman tidak menunggu SMTP. Kalau SMTP gagal,
        // Laravel mencatatnya di log; pengunjung tidak melihat bedanya.
        // Status dari broker (terkirim / tidak ada / ditahan throttle) sengaja DIABAIKAN: semuanya
        // dijawab sama supaya halaman ini tidak bisa dipakai untuk menebak email admin.
        Password::sendResetLink(
            ['email' => $this->email, fn ($query) => $query->where('is_admin', true)],
            function ($user, string $token): void {
                \Illuminate\Support\defer(fn () => $user->sendPasswordResetNotification($token));
            },
        );

        $this->sent = true;
    }
};
?>

<div class="flex min-h-screen items-center justify-center bg-mist px-5 py-12 text-ink">
    <div class="w-full max-w-md">

        <a href="/" class="mb-8 flex items-center justify-center gap-3">
            <img src="{{ asset('assets/images/nautivance-favicon.png') }}" alt="Nautivance logo" class="size-12 object-contain">
            <span class="font-serif text-2xl font-extrabold tracking-wider text-navy">NAUTIVANCE</span>
        </a>

        <div class="rounded-2xl border border-[#e4eaf0] bg-white p-8 shadow-[0_8px_25px_rgba(11,35,60,.05)]">
            @if ($sent)
                <h1 class="font-serif text-3xl leading-tight text-navy">Cek email Anda</h1>
                <p class="mt-3 text-sm text-muted" role="status">
                    Jika alamat itu terdaftar sebagai admin, tautan untuk membuat password baru sudah dikirim.
                    Tautan berlaku {{ $this->expireMinutes }} menit dan hanya bisa dipakai sekali.
                </p>
                <p class="mt-3 text-sm text-muted">
                    Belum masuk? Cek folder spam, lalu tunggu sebentar sebelum meminta lagi.
                </p>

                <a href="{{ $this->loginUrl }}" wire:navigate
                   class="mt-7 block w-full rounded-lg bg-gold px-5 py-3.5 text-center font-extrabold text-ink transition
                          hover:brightness-95 focus:outline-none focus:ring-4 focus:ring-gold/40">
                    Kembali ke login
                </a>
                <p class="mt-5 text-center">
                    <button type="button" wire:click="$set('sent', false)" class="text-sm font-semibold text-ocean hover:underline">
                        Gunakan email lain
                    </button>
                </p>
            @else
                <h1 class="font-serif text-3xl leading-tight text-navy">Lupa password?</h1>
                <p class="mt-1 text-sm text-muted">Masukkan email akun admin. Kami kirim tautan untuk membuat password baru.</p>

                <form wire:submit="send" class="mt-7 space-y-5" novalidate>
                    <div>
                        <label for="email" class="mb-1.5 block text-sm font-semibold text-[#33465c]">Email</label>
                        <input id="email" type="email" wire:model="email" required autofocus
                               autocomplete="username" inputmode="email" placeholder="admin@nautivance.com"
                               class="w-full rounded-lg border px-4 py-3.5 text-[15px] outline-none transition
                                      focus:border-ocean focus:ring-4 focus:ring-ocean/15
                                      @error('email') border-red-400 @else border-[#cbd6e2] @enderror">
                        @error('email')
                            <p class="mt-1.5 text-sm text-red-600" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <button type="submit" wire:loading.attr="disabled" wire:target="send"
                            class="w-full rounded-lg bg-gold px-5 py-3.5 font-extrabold text-ink transition
                                   hover:brightness-95 focus:outline-none focus:ring-4 focus:ring-gold/40
                                   disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="send">Kirim tautan</span>
                        <span wire:loading wire:target="send">Mengirim…</span>
                    </button>
                </form>

                <p class="mt-5 text-center">
                    <a href="{{ $this->loginUrl }}" wire:navigate class="text-sm font-semibold text-ocean hover:underline">Kembali ke login</a>
                </p>
            @endif
        </div>
    </div>
</div>