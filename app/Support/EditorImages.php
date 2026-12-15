<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Gambar yang disisipkan di editor TIDAK langsung disimpan ke storage.
 * Di editor gambar hanya tampil lewat alamat sementara browser (blob:), dan filenya ditahan
 * di upload sementara Livewire. Saat artikel benar-benar disimpan, resolve() mengganti alamat
 * blob dengan alamat permanen /storage/media/..., lalu store() menulis filenya ke disk.
 */
class EditorImages
{
    public const RULES = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'];

    private const ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^' . self::ID . '$/', $id);
    }

    /**
     * @param  array<string, mixed>  $uploads  hasil upload sementara Livewire, kuncinya id gambar
     * @return array{0: string, 1: array<string, mixed>, 2: bool}
     *         [HTML dengan alamat permanen, rencana simpan [nama file => upload], ada gambar yang tidak bisa dipasangkan]
     */
    public static function resolve(string $html, array $uploads): array
    {
        if (! preg_match_all('#blob:[^"\'\s<>]*?/(' . self::ID . ')(?=["\'\s>])#', $html, $matches, PREG_SET_ORDER)) {
            return [$html, [], false];
        }

        $replace = [];
        $plan = [];
        $named = [];
        $missing = false;

        foreach ($matches as [$full, $id]) {
            if (isset($replace[$full])) {
                continue;
            }

            $id = strtolower($id);

            if (! isset($named[$id])) {
                $file = $uploads[$id] ?? null;
                $ext = $file && method_exists($file, 'exists') && $file->exists()
                    ? strtolower((string) $file->guessExtension())
                    : '';

                if (! in_array($ext, self::EXTENSIONS, true)) {
                    $missing = true;

                    continue;
                }

                $name = Str::random(40) . '.' . $ext;
                $named[$id] = $name;
                $plan[$name] = $file;
            }

            $replace[$full] = '/storage/media/' . $named[$id];
        }

        return [strtr($html, $replace), $plan, $missing];
    }

    /**
     * Tulis file ke disk publik. Path yang berhasil ditulis dimasukkan ke $stored supaya
     * pemanggil bisa menghapusnya lagi kalau penyimpanan artikel gagal.
     */
    public static function store(array $plan, array &$stored): void
    {
        foreach ($plan as $name => $file) {
            $path = $file->storeAs('media', $name, 'public');

            if (! $path) {
                throw new \RuntimeException('Gagal menyimpan gambar editor.');
            }

            $stored[] = $path;
        }
    }
}