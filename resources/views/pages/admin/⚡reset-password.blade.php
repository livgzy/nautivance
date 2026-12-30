<?php

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::guest')] #[Title('Atur Ulang Password — Nautivance')] class extends Component
{
    // Terkunci: browser tidak bisa mengubahnya lewat request Livewire.
    #[Locked]
    public string $token = '';

    #[Locked]
    public string $email = '';

    #[Locked]
    public bool $linkValid = true;

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $email = request()->query('email');

        $this->token = $token;
        $this->email = is_string($email) ? $email : '';
        $this->linkValid = $this->tokenIsValid();
    }

    #[Computed]
    public function loginUrl(): string
    {
        return Route::has('login')
            ? route('login')
            : (Route::has('admin.login') ? route('admin.login') : url('/admin/login'));
    }

    public function resetPassword(): void
    {
        $key = 'reset-ip|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages([
                'password' => 'Terlalu banyak percobaan. Coba lagi dalam '.ceil(RateLimiter::availableIn($key) / 60).' menit.',
            ]);
        }

        // Aturan kekuatan password mengikuti Password::defaults() (bisa diatur di AppServiceProvider).
        $this->validate([
            'password' => ['required', 'string', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        RateLimiter::hit($key, 900);

        $status = Password::reset(
            $this->credentials([
                'token' => $this->token,
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
            ]),
            function ($user, string $password): void {
                $user->forceFill(['password' => Hash::make($password)])
                    ->setRememberToken(Str::random(60));
                $user->save();

                // Cabut semua sesi lama akun ini (hanya berlaku bila SESSION_DRIVER=database).
                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))
                        ->table(config('session.table', 'sessions'))
                        ->where('user_id', $user->getAuthIdentifier())
                        ->delete();
                }

                event(new PasswordReset($user));
            },
        );

        if ($status === Password::PasswordReset) {
            RateLimiter::clear($key);
            session()->flash('status', 'Password berhasil diubah. Silakan login dengan password baru.');
            $this->redirect($this->loginUrl, navigate: true);

            return;
        }

        // Tidak ada akun admin dengan email itu, atau token salah / kedaluwarsa / sudah dipakai.
        // Keduanya dijawab sama.
        $this->linkValid = false;
        $this->reset('password', 'password_confirmation');
    }

    // Kredensial untuk broker: email + hanya akun admin.
    private function credentials(array $extra = []): array
    {
        return ['email' => $this->email, fn ($query) => $query->where('is_admin', true)] + $extra;
    }

    private function tokenIsValid(): bool
    {
        if ($this->email === '' || $this->token === '') {
            return false;
        }

        $user = Password::getUser($this->credentials());

        return $user !== null && Password::tokenExists($user, $this->token);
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
            @if (! $linkValid)
                <h1 class="font-serif text-3xl leading-tight text-navy">Tautan tidak berlaku</h1>
                <p class="mt-3 text-sm text-muted" role="alert">
                    Tautan ini sudah kedaluwarsa, sudah dipakai, atau tidak valid. Minta tautan baru untuk melanjutkan.
                </p>

                <a href="{{ route('password.request') }}" wire:navigate
                   class="mt-7 block w-full rounded-lg bg-gold px-5 py-3.5 text-center font-extrabold text-ink transition
                          hover:brightness-95 focus:outline-none focus:ring-4 focus:ring-gold/40">
                    Minta tautan baru
                </a>
                <p class="mt-5 text-center">
                    <a href="{{ $this->loginUrl }}" wire:navigate class="text-sm font-semibold text-ocean hover:underline">Kembali ke login</a>
                </p>
            @else
                <h1 class="font-serif text-3xl leading-tight text-navy">Buat password baru</h1>
                <p class="mt-1 text-sm text-muted">Setelah disimpan, Anda perlu login ulang dengan password baru.</p>

                <form wire:submit="resetPassword" class="mt-7 space-y-5" novalidate>
                    <div>
                        <label for="email" class="mb-1.5 block text-sm font-semibold text-[#33465c]">Email</label>
                        <input id="email" type="email" value="{{ $email }}" readonly autocomplete="username"
                               class="w-full rounded-lg border border-[#cbd6e2] bg-slate-50 px-4 py-3.5 text-[15px] text-slate-600 outline-none">
                    </div>

                    <div x-data="{ show: false }" class="space-y-5">
                        <div>
                            <label for="password" class="mb-1.5 block text-sm font-semibold text-[#33465c]">Password baru</label>
                            <div class="relative">
                                <input id="password" wire:model="password" required autofocus
                                       :type="show ? 'text' : 'password'"
                                       autocomplete="new-password"
                                       class="w-full rounded-lg border px-4 py-3.5 pr-12 text-[15px] outline-none transition
                                              focus:border-ocean focus:ring-4 focus:ring-ocean/15
                                              @error('password') border-red-400 @else border-[#cbd6e2] @enderror">

                                <button type="button"
                                        @click="show = !show"
                                        class="absolute inset-y-0 right-0 flex items-center px-4 text-navy hover:text-ocean"
                                        :aria-label="show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'">
                                    <x-lucide-eye x-show="!show" class="size-5"/>
                                    <x-lucide-eye-off x-show="show" class="size-5"/>
                                </button>
                            </div>
                            @error('password')
                                <p class="mt-1.5 text-sm text-red-600" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password_confirmation" class="mb-1.5 block text-sm font-semibold text-[#33465c]">Ulangi password baru</label>
                            <input id="password_confirmation" wire:model="password_confirmation" required
                                   :type="show ? 'text' : 'password'"
                                   autocomplete="new-password"
                                   class="w-full rounded-lg border border-[#cbd6e2] px-4 py-3.5 text-[15px] outline-none transition
                                          focus:border-ocean focus:ring-4 focus:ring-ocean/15">
                        </div>
                    </div>

                    <button type="submit" wire:loading.attr="disabled" wire:target="resetPassword"
                            class="w-full rounded-lg bg-gold px-5 py-3.5 font-extrabold text-ink transition
                                   hover:brightness-95 focus:outline-none focus:ring-4 focus:ring-gold/40
                                   disabled:cursor-not-allowed disabled:opacity-60">
                        <span wire:loading.remove wire:target="resetPassword">Simpan password</span>
                        <span wire:loading wire:target="resetPassword">Menyimpan…</span>
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>