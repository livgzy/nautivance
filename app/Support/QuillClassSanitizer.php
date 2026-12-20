<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Menyaring atribut class dan style pada isi artikel dari editor Quill.
 *
 * - class : hanya class buatan editor (rata teks, indentasi, ukuran, doc-link). Class lain, misalnya
 *           class Tailwind yang diselipkan, dibuang sehingga isi artikel tidak bisa mengubah tata letak halaman.
 * - style : hanya "color" dan "background-color" dengan nilai #hex atau rgb(r, g, b). Properti lain
 *           (position, url(), dan seterusnya) dan nilai lain dibuang. Yang diteruskan adalah nilai
 *           hasil normalisasi kita sendiri, bukan teks asli dari browser.
 */
final class QuillClassSanitizer implements AttributeSanitizerInterface
{
    public static function allowed(string $token): bool
    {
        return (bool) preg_match(
            '/^(?:ql-align-(?:center|right|justify)|ql-indent-[1-8]|ql-size-(?:small|large|huge)|doc-link)$/D',
            $token
        );
    }

    /** Mengembalikan warna yang sudah dinormalisasi, atau null kalau bentuknya tidak dikenal. */
    public static function color(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iD', $value)) {
            return strtolower($value);
        }

        if (preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/iD', $value, $m)
            && max((int) $m[1], (int) $m[2], (int) $m[3]) <= 255) {
            return 'rgb(' . (int) $m[1] . ', ' . (int) $m[2] . ', ' . (int) $m[3] . ')';
        }

        return null;
    }

    public static function style(string $value): ?string
    {
        $found = [];

        foreach (explode(';', $value) as $declaration) {
            $parts = explode(':', $declaration, 2);

            if (count($parts) !== 2) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            $color = in_array($property, ['color', 'background-color'], true) ? self::color($parts[1]) : null;

            if ($color !== null) {
                $found[$property] = $color; // deklarasi terakhir menang, seperti di browser
            }
        }

        // Urutan tetap (color dulu): halaman artikel memakai span[style^=color] untuk membedakan teks berwarna.
        $out = [];
        foreach (['color', 'background-color'] as $property) {
            if (isset($found[$property])) {
                $out[] = $property . ': ' . $found[$property];
            }
        }

        return $out === [] ? null : implode('; ', $out);
    }

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['class', 'style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'style') {
            return self::style($value);
        }

        $tokens = preg_split('/\s+/', trim($value)) ?: [];
        $kept = array_values(array_unique(array_filter($tokens, self::allowed(...))));

        return $kept === [] ? null : implode(' ', $kept);
    }
}