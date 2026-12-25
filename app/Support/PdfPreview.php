<?php

namespace App\Support;

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParserException;
use setasign\Fpdi\PdfReader\PdfReaderException;

/**
 * Membuat file pratinjau berisi halaman-halaman pilihan admin dari sebuah PDF, memakai FPDI.
 *
 *   composer require setasign/fpdi setasign/fpdf
 *
 * Halaman ditulis sebagai rentang, contoh "1-3,5,8-9". Hasilnya selalu urut dan tanpa duplikat.
 * Pratinjau tidak pernah boleh memuat seluruh halaman, supaya file lengkap tetap terkunci.
 *
 * Batas FPDI versi gratis: tidak bisa membaca PDF 1.5+ dengan cross-reference terkompresi
 * (umum dari Word atau Google Docs baru) maupun PDF terenkripsi. File seperti itu ditolak
 * dengan pesan yang jelas dan tetap terkunci tanpa pratinjau.
 */
class PdfPreview
{
    /** Daftar nomor halaman dari "1-3,5", atau null kalau tulisannya tidak valid. */
    public static function numbers(string $range): ?array
    {
        $range = preg_replace('/\s+/', '', $range) ?? '';

        if ($range === '' || strlen($range) > 100
            || ! preg_match('/^\d{1,4}(-\d{1,4})?(,\d{1,4}(-\d{1,4})?)*$/', $range)) {
            return null;
        }

        $out = [];

        foreach (explode(',', $range) as $part) {
            [$from, $to] = array_pad(explode('-', $part, 2), 2, null);
            $from = (int) $from;
            $to = $to === null ? $from : (int) $to;

            if ($from < 1 || $to < $from) {
                return null;
            }

            for ($i = $from; $i <= $to; $i++) {
                $out[$i] = $i;
            }
        }

        ksort($out);

        return array_values($out);
    }

    /** Bentuk baku: "3, 1-2, 2" menjadi "1-3". Null kalau tidak valid. */
    public static function normalize(string $range): ?string
    {
        $numbers = self::numbers($range);

        if ($numbers === null) {
            return null;
        }

        $parts = [];
        $start = $prev = $numbers[0];

        foreach (array_slice($numbers, 1) as $n) {
            if ($n === $prev + 1) {
                $prev = $n;

                continue;
            }

            $parts[] = $start === $prev ? (string) $start : "$start-$prev";
            $start = $prev = $n;
        }

        $parts[] = $start === $prev ? (string) $start : "$start-$prev";

        return implode(',', $parts);
    }

    /**
     * @return array{ok: bool, pages: int, total: int, message: string}
     */
    public static function make(string $source, string $destination, string $range): array
    {
        $fail = fn (string $m, int $total = 0) => ['ok' => false, 'pages' => 0, 'total' => $total, 'message' => $m];

        $numbers = self::numbers($range);

        if ($numbers === null) {
            return $fail('Halaman pratinjau tidak valid. Tulis seperti "1-3" atau "1-3,5".');
        }

        if (! class_exists(Fpdi::class)) {
            return $fail('FPDI belum terpasang. Jalankan: composer require setasign/fpdi setasign/fpdf');
        }

        if (! is_file($source) || ! is_readable($source)) {
            return $fail('File PDF sumber tidak ditemukan atau tidak bisa dibaca.');
        }

        $total = 0;

        try {
            $pdf = new Fpdi();
            $pdf->SetAutoPageBreak(false);

            $total = (int) $pdf->setSourceFile($source);

            if ($total < 2) {
                return $fail('PDF hanya 1 halaman, jadi pratinjau akan sama dengan isi penuh. Pratinjau tidak dibuat.', $total);
            }

            $highest = max($numbers);

            if ($highest > $total) {
                return $fail("Halaman $highest tidak ada. PDF ini hanya $total halaman.", $total);
            }

            if (count($numbers) >= $total) {
                return $fail("Pratinjau tidak boleh memuat semua halaman (PDF ini $total halaman). Kurangi halaman pratinjau.", $total);
            }

            foreach ($numbers as $page) {
                $tpl = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($tpl);

                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl);
            }

            $pdf->Output('F', $destination);
        } catch (\Throwable $e) {
            @unlink($destination);

            return $fail(self::errorMessage($e), $total);
        }

        if (! is_file($destination) || filesize($destination) === 0) {
            @unlink($destination);

            return $fail('FPDI gagal menulis file pratinjau.', $total);
        }

        return ['ok' => true, 'pages' => count($numbers), 'total' => $total, 'message' => ''];
    }

    private static function errorMessage(\Throwable $e): string
    {
        $code = $e->getCode();

        if ($code === CrossReferenceException::COMPRESSED_XREF) {
            return 'PDF ini memakai kompresi modern (PDF 1.5+) yang tidak didukung FPDI. Coba simpan ulang lewat "Print to PDF" atau ubah ke PDF versi 1.4, lalu unggah lagi.';
        }

        if ($code === CrossReferenceException::ENCRYPTED) {
            return 'PDF terenkripsi atau diberi kata sandi, jadi tidak bisa dipecah. Unggah PDF tanpa proteksi.';
        }

        if ($e instanceof PdfParserException || $e instanceof PdfReaderException) {
            return 'PDF tidak bisa dibaca (rusak atau bukan PDF). Pastikan file berformat PDF yang valid.';
        }

        return 'FPDI gagal memecah PDF.';
    }
}