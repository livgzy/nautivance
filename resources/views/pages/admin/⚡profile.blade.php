<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::admin')] #[Title('Profil')] class extends Component
{
    public string $name = '';

    public string $email = '';

    public string $current_password = '';

    public function mount(): void
    {
        $user = Auth::user();

        $this->name = (string) $user->name;
        $this->email = (string) $user->email;
    }

    public function save(): void
    {
        // Selalu ambil akun dari sesi, jangan pernah dari input/properti publik.
        $user = Auth::user();
        abort_unless($user !== null && $user->is_admin, 403);

        // Rapikan input: spasi ganda jadi satu, email huruf kecil.
        $this->name = trim((string) preg_replace('/\s+/u', ' ', $this->name));
        $this->email = Str::lower(trim($this->email));

        $emailChanged = $this->email !== Str::lower((string) $user->email);

        $this->validate(
            [
                'name' => ['required', 'string', 'min:2', 'max:100', 'not_regex:/[<>]/'],
                'email' => [
                    'required', 'string', 'email:rfc', 'max:255',
                    Rule::unique($user->getTable(), 'email')->ignore($user->getKey()),
                ],
                'current_password' => $emailChanged ? ['required', 'string', 'max:255'] : ['nullable'],
            ],
            [
                'name.required' => 'Nama wajib diisi.',
                'name.min' => 'Nama minimal 2 karakter.',
                'name.max' => 'Nama maksimal 100 karakter.',
                'name.not_regex' => 'Nama tidak boleh memuat tanda < atau >.',
                'email.required' => 'Email wajib diisi.',
                'email.email' => 'Format email tidak valid.',
                'email.max' => 'Email maksimal 255 karakter.',
                'email.unique' => 'Email ini sudah dipakai akun lain.',
                'current_password.required' => 'Masukkan password saat ini untuk mengganti email.',
            ],
        );

        // Ganti email = ganti identitas login, jadi minta password dan batasi tebakan.
        if ($emailChanged) {
            $key = 'profile-password|'.$user->getKey();

            if (RateLimiter::tooManyAttempts($key, 5)) {
                $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

                throw ValidationException::withMessages([
                    'current_password' => "Terlalu banyak percobaan. Coba lagi dalam {$minutes} menit.",
                ]);
            }

            if (! Hash::check($this->current_password, (string) $user->getAuthPassword())) {
                RateLimiter::hit($key, 900);
                $this->current_password = '';

                throw ValidationException::withMessages([
                    'current_password' => 'Password saat ini salah.',
                ]);
            }

            RateLimiter::clear($key);
        }

        $this->current_password = '';

        if ($this->name === (string) $user->name && ! $emailChanged) {
            $this->dispatch('notify', message: 'Tidak ada perubahan untuk disimpan.', type: 'success');

            return;
        }

        $changes = ['name' => $this->name];
        if ($emailChanged) {
            $changes['email'] = $this->email;
        }

        $user->forceFill($changes)->save();

        session()->flash('success', $emailChanged
            ? 'Profil diperbarui. Gunakan email baru saat login berikutnya.'
            : 'Profil berhasil diperbarui.');

        // Muat ulang halaman supaya nama di sidebar dan menu atas ikut berubah.
        $this->redirect(route('admin.profile'), navigate: true);
    }
};
?>

@php
    $user = auth()->user();
    $input = 'w-full rounded-lg border bg-white px-3 py-3 text-base text-[#10243a] placeholder:text-slate-400 focus:outline-none focus:ring-2 sm:py-2.5 sm:text-sm';
    $label = 'mb-1.5 block text-sm font-semibold text-slate-700';
@endphp

<div class="mx-auto max-w-2xl space-y-5 sm:space-y-6"
     x-data="{ original: @js(\Illuminate\Support\Str::lower((string) $user->email)) }">

    {{-- Ringkasan akun --}}
    <div class="flex items-center gap-4">
        <div class="flex size-14 shrink-0 items-center justify-center rounded-full bg-[#0a3768] font-serif text-xl font-bold text-white sm:size-16 sm:text-2xl">
            {{ method_exists($user, 'initials') ? $user->initials() : \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr((string) $user->name, 0, 1)) }}
        </div>
        <div class="min-w-0">
            <p class="truncate font-serif text-lg font-bold sm:text-xl">{{ $user->name }}</p>
            <p class="truncate text-sm text-slate-500">{{ $user->email }}</p>
        </div>
    </div>

    <form wire:submit="save" novalidate class="space-y-5 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6">
        <div>
            <h2 class="font-serif text-lg font-bold">Data akun</h2>
            <p class="mt-1 text-sm text-slate-500">Ubah nama yang tampil di dashboard dan email untuk login.</p>
        </div>

        <div>
            <label for="name" class="{{ $label }}">Nama</label>
            <input id="name" type="text" wire:model="name" maxlength="100" autocomplete="name" required
                   @error('name') aria-invalid="true" aria-describedby="name-error" @enderror
                   class="{{ $input }} @error('name') border-red-400 focus:border-red-500 focus:ring-red-200 @else border-slate-200 focus:border-[#1474bd] focus:ring-[#1474bd]/20 @enderror">
            @error('name') <p id="name-error" role="alert" class="mt-1.5 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="email" class="{{ $label }}">Email</label>
            <input id="email" type="email" wire:model="email" maxlength="255" autocomplete="email" required
                   @error('email') aria-invalid="true" aria-describedby="email-error" @else aria-describedby="email-hint" @enderror
                   class="{{ $input }} @error('email') border-red-400 focus:border-red-500 focus:ring-red-200 @else border-slate-200 focus:border-[#1474bd] focus:ring-[#1474bd]/20 @enderror">
            @error('email')
                <p id="email-error" role="alert" class="mt-1.5 text-sm text-red-600">{{ $message }}</p>
            @else
                <p id="email-hint" class="mt-1.5 text-xs text-slate-500">Dipakai untuk login dan menerima tautan reset password.</p>
            @enderror
        </div>

        {{-- Muncul hanya saat email diubah. Server tetap mewajibkannya, ini cuma tampilan. --}}
        <div x-show="$wire.email.trim().toLowerCase() !== original" x-cloak x-transition
             class="rounded-xl border border-amber-200 bg-amber-50 p-4">
            <label for="current_password" class="{{ $label }}">Password saat ini</label>
            <input id="current_password" type="password" wire:model="current_password" maxlength="255" autocomplete="current-password"
                   @error('current_password') aria-invalid="true" aria-describedby="current-password-error" @else aria-describedby="current-password-hint" @enderror
                   class="{{ $input }} @error('current_password') border-red-400 focus:border-red-500 focus:ring-red-200 @else border-amber-300 focus:border-[#1474bd] focus:ring-[#1474bd]/20 @enderror">
            @error('current_password')
                <p id="current-password-error" role="alert" class="mt-1.5 text-sm text-red-600">{{ $message }}</p>
            @else
                <p id="current-password-hint" class="mt-1.5 text-xs text-amber-800">Diperlukan setiap kali email diganti, supaya akun tidak bisa diambil alih dari sesi yang terbuka.</p>
            @enderror
        </div>

        <div class="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-end">
            @if (Route::has('admin.dashboard'))
                <a href="{{ route('admin.dashboard') }}" wire:navigate
                   class="inline-flex min-h-11 items-center justify-center rounded-lg px-4 text-sm font-semibold text-slate-600 hover:bg-slate-100">Kembali ke dashboard</a>
            @endif
            <button type="submit" wire:loading.attr="disabled" wire:target="save"
                    class="inline-flex min-h-11 items-center justify-center rounded-lg bg-[#d7a72b] px-6 text-sm font-extrabold text-[#10243a] transition hover:brightness-95 focus:outline-none focus:ring-2 focus:ring-[#d7a72b]/50 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60">
                <span wire:loading.remove wire:target="save">Simpan perubahan</span>
                <span wire:loading wire:target="save">Menyimpan…</span>
            </button>
        </div>
    </form>
</div>