<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Support\CategoryFieldSchema;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mengisi field tambahan awal untuk lima kategori Nautivance (career, guide, education, jobs, resources),
 * setara dengan kolom tabel detail yang lama. Hanya kategori yang SUDAH ada dan field-nya masih kosong yang diisi;
 * seeder aman dijalankan ulang. Setelah itu semuanya bisa diubah dari halaman Kategori.
 *
 * Format baris: [label, key, jenis, wajib, pilihan]
 */
class CategoryFieldPresetSeeder extends Seeder
{
    public function run(): void
    {
        if (! CategoryFieldSchema::columnExists()) {
            $this->command?->warn('Kolom categories.field_schema / articles.field_values belum ada. Tambahkan di migration categories dan articles dulu.');

            return;
        }

        $presets = [
            'career' => [
                ['Tahap karier', 'career_stage', 'select', false, ['Cadet', 'Mualim III', 'Mualim II', 'Mualim I', 'Captain']],
                ['Topik', 'topic', 'text', false],
            ],
            'guide' => [
                ['Kode sertifikat', 'certificate_code', 'text', false],
                ['Pangkat yang berlaku', 'applicable_rank', 'text', false],
            ],
            'education' => [
                ['Penyelenggara', 'provider', 'text', true],
                ['Batas pendaftaran', 'deadline', 'date', true],
                ['Besar pendanaan', 'funding_amount', 'text', false],
                ['Link pendaftaran', 'application_url', 'url', false],
            ],
            'jobs' => [
                ['Perusahaan', 'company_name', 'text', true],
                ['Lokasi', 'location', 'text', false],
                ['Link melamar', 'apply_url', 'url', true],
                ['Kisaran gaji', 'salary_range', 'text', false],
                ['Tipe pekerjaan', 'job_type', 'select', false, ['Full-time', 'Part-time', 'Kontrak', 'Magang']],
            ],
            'resources' => [
                ['File', 'file', 'file', true],
            ],
        ];

        foreach ($presets as $slug => $rows) {
            $category = Category::where('slug', $slug)->first();

            if (! $category || CategoryFieldSchema::for($category) !== []) {
                continue;
            }

            $schema = [];
            $used = [];

            foreach ($rows as $row) {
                [$label, $key, $type, $required, $options] = array_pad($row, 5, null);

                do {
                    $id = Str::lower(Str::random(8));
                } while (isset($used[$id]));

                $used[$id] = true;

                $schema[] = [
                    'id' => $id,
                    'key' => $key,
                    'label' => $label,
                    'type' => $type,
                    'required' => $required,
                    'options' => $type === 'select' ? $options : null,
                    'help' => null,
                ];
            }

            DB::table('categories')->where('id', $category->id)->update([
                'field_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        }
    }
}