<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\ChatbotNode;

class ChatbotSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // if (ChatbotNode::query()->exists()) {
        //     return;
        // }

        $root = ChatbotNode::create([
            'parent_id' => null,
            'label' => 'Menu utama',
            'answer' => ChatbotNode::DEFAULT_GREETING,
            'sort_order' => 0,
        ]);

        $this->insert($root->id, [
            ['Tentang Nautivance',
                "Nautivance adalah situs informasi untuk profesional dan calon profesional maritim: panduan, karier, pendidikan, lowongan, dan sumber daya.",
                [
                    ['Apa saja isi situs ini?',
                        "Ada lima kelompok utama:\n- Career\n- Seafarer Guide\n- Education\n- Jobs\n- Resources\n\nSemua bisa dibuka dari menu di bagian atas situs."],
                    ['Bagaimana mencari artikel?',
                        "Gunakan halaman pencarian di menu atas, lalu pilih kategori kalau ingin mempersempit hasil."],
                ]],
            ['Karier pelaut',
                "Kumpulan artikel tentang jenjang karier, CV, dan persiapan wawancara ada di /category/career",
                [
                    ['Jenjang karier di kapal',
                        "Secara umum jenjang perwira dek dimulai dari kadet, lalu naik bertahap sesuai sertifikat dan masa berlayar. Rinciannya ada di /category/career"],
                    ['Tips CV dan wawancara',
                        "Cari panduan menulis CV dan persiapan wawancara di /category/career atau gunakan pencarian dengan kata kunci \"CV\"."],
                ]],
            ['Sertifikat dan panduan',
                "Panduan tentang sertifikat, aturan, dan operasi kapal ada di /category/guide",
                [
                    ['Apa itu STCW?',
                        "STCW (Standards of Training, Certification and Watchkeeping for Seafarers) adalah konvensi IMO yang mengatur standar pelatihan, sertifikasi, dan tugas jaga bagi pelaut."],
                    ['Cara memperpanjang sertifikat',
                        "Prosedur resmi bisa berbeda tergantung jenis sertifikat. Baca panduannya di /category/guide dan pastikan mengecek ketentuan terbaru ke instansi yang menerbitkan sertifikat."],
                ]],
            ['Beasiswa dan pendidikan',
                "Info beasiswa dan peluang studi maritim ada di /category/education",
                [
                    ['Bagaimana cara mendaftar beasiswa?',
                        "Setiap artikel beasiswa mencantumkan penyelenggara, batas pendaftaran, dan link pendaftaran resmi. Buka artikelnya dan ikuti link di bagian informasi."],
                ]],
            ['Lowongan kerja',
                "Lowongan di bidang pelayaran, pelabuhan, dan jasa maritim ada di /category/jobs",
                [
                    ['Bagaimana cara melamar?',
                        "Buka artikel lowongan, lalu klik tombol link melamar. Pendaftaran dilakukan di situs perusahaan yang bersangkutan."],
                ]],
            ['Unduhan dan template',
                "Template, checklist, dan dokumen siap pakai ada di /category/resources",
                []],
        ]);
    }

    private function insert(int $parentId, array $items): void
    {
        foreach ($items as $i => $item) {
            [$label, $answer] = $item;
            $children = $item[2] ?? [];

            $node = ChatbotNode::create([
                'parent_id' => $parentId,
                'label' => $label,
                'answer' => $answer,
                'sort_order' => $i + 1,
            ]);

            if ($children !== []) {
                $this->insert($node->id, $children);
            }
        }
    }
}
