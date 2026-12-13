<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use App\Support\CategoryFieldSchema;
use Illuminate\Database\Seeder;

/**
 * Artikel contoh untuk tes tampilan, pagination, dan pencarian.
 *
 * Tidak ada tabel detail per jenis: isian khusus tiap artikel disimpan di kolom JSON articles.field_values,
 * dengan key yang sama seperti field bawaan di CategoryFieldPresetSeeder (career_stage, company_name, dst).
 * Jadi seeder ini dijalankan SETELAH kategori dibuat; field-nya dipastikan ada lewat pemanggilan di awal run().
 */
class ArticleSeeder extends Seeder
{
    private ?User $author = null;

    /** @var array<string, int> slug kategori => id */
    private array $categoryIds = [];

    private function richContent(int $imageSeed, string $docLabel): string
    {
        return <<<HTML
        <p>Lorem ipsum dolor sit amet, <strong>consectetur adipiscing elit</strong>, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. Ut enim ad minim veniam, quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea commodo consequat.</p>

        <p>Duis aute irure dolor in reprehenderit in voluptate velit esse cillum dolore eu fugiat nulla pariatur. <em>Excepteur sint occaecat cupidatat non proident</em>, sunt in culpa qui officia deserunt mollit anim id est laborum.</p>

        <img src="https://picsum.photos/800/450?random={$imageSeed}" alt="Ilustrasi artikel">

        <p>Beberapa poin penting:</p>
        <ul>
            <li>Lorem ipsum dolor sit amet consectetur adipiscing elit</li>
            <li>Sed do eiusmod tempor incididunt ut labore et dolore magna</li>
            <li>Ut enim ad minim veniam quis nostrud exercitation ullamco</li>
        </ul>

        <p>Untuk referensi lebih lanjut, kunjungi <a href="https://www.imo.org" target="_blank" rel="noopener">situs resmi IMO</a>, atau unduh dokumen pendukungnya di bawah ini:</p>

        <p><a href="/storage/documents/contoh-dokumen.pdf" target="_blank" rel="noopener" class="doc-link">📄 {$docLabel}</a></p>
        HTML;
    }

    public function run(): void
    {
        if (! CategoryFieldSchema::columnExists()) {
            $this->command?->warn('Kolom categories.field_schema / articles.field_values belum ada. Tambahkan di migration categories dan articles dulu.');

            return;
        }

        // Pastikan field bawaan kelima kategori sudah ada (hanya mengisi yang masih kosong).
        $this->call(CategoryFieldPresetSeeder::class);

        $this->author = User::where('is_admin', 1)->first() ?? User::first();
        $this->categoryIds = Category::pluck('id', 'slug')->all();

        $this->seedCareer();
        $this->seedGuide();
        $this->seedEducation();
        $this->seedJobs();
        $this->seedResources();
    }

    /**
     * Membuat/memperbarui satu artikel beserta isian field tambahannya.
     * $fields: key => nilai. Nilai kosong (null / '') dibuang. Hanya key yang ada di definisi kategori yang disimpan.
     */
    private function article(string $categorySlug, string $slug, array $attrs, array $fields): Article
    {
        $category = Category::where('slug', $categorySlug)->firstOrFail();

        $article = Article::updateOrCreate(['slug' => $slug], [
            'category_id' => $this->categoryIds[$categorySlug],
            'user_id' => $this->author?->id,
            'status' => 'published',
        ] + $attrs);

        $allowed = array_column(CategoryFieldSchema::for($category), 'key');
        $values = array_filter(
            array_intersect_key($fields, array_flip($allowed)),
            fn ($v) => $v !== null && $v !== '',
        );

        // Isi lama ditimpa; toStorage() menyesuaikan dengan ada/tidaknya cast array di model Article.
        $article->forceFill(['field_values' => CategoryFieldSchema::toStorage($article, $values)])->save();

        return $article;
    }

    /** Atribut umum satu artikel contoh. */
    private function attrs(string $title, string $excerpt, int $seed, string $docLabel, int $daysAgo): array
    {
        return [
            'title' => $title,
            'excerpt' => $excerpt,
            'thumbnail' => "https://picsum.photos/600/400?random={$seed}",
            'content' => $this->richContent($seed, $docLabel),
            'published_at' => $daysAgo === 0 ? now() : now()->subDays($daysAgo),
        ];
    }

    private function seedCareer(): void
    {
        // 2 artikel awal.
        $this->article('career', 'cara-menyusun-cv-pelaut',
            $this->attrs('Cara Menyusun CV Pelaut yang Menarik Perekrut', 'Panduan singkat menyusun CV pelaut supaya lebih dilirik perusahaan pelayaran.', 1, 'Unduh Template CV Pelaut (PDF)', 0),
            ['career_stage' => 'Cadet', 'topic' => 'CV Tips']
        );

        $this->article('career', 'lorem-ipsum-dolor',
            $this->attrs(
                'Do sint sit ad officia ullamco amet Lorem velit officia sint eiusmod minim. ',
                'Do eiusmod labore sunt sit fugiat exercitation nostrud nostrud sint ullamco. Laborum in eiusmod sunt ut fugiat officia. Do velit minim eu mollit duis. Nostrud laboris occaecat ea culpa Lorem fugiat culpa nostrud eiusmod reprehenderit. Laboris cupidatat duis aliqua duis ipsum amet ipsum dolor culpa.',
                1, 'Quis officia officia laborum aliquip ipsum sint officia consectetur aliquip.', 0
            ),
            ['career_stage' => 'Cadet', 'topic' => 'Cadet Tips']
        );

        // Tambahan untuk tes pagination & search.
        $items = [
            ['5-kesalahan-wawancara-kerja-pelayaran', '5 Kesalahan Umum Saat Wawancara Kerja di Perusahaan Pelayaran', 'Hindari kesalahan-kesalahan ini supaya peluang diterima kerja makin besar.', 'Cadet', 'Interview Tips'],
            ['jenjang-karier-di-kapal', 'Jenjang Karier di Kapal: Dari Kadet Sampai Kapten', 'Memahami tahapan karier pelaut dari awal sampai posisi tertinggi.', 'Mualim III', 'Career Path'],
            ['tips-negosiasi-gaji-perwira-pemula', 'Tips Negosiasi Gaji untuk Perwira Pelayaran Pemula', 'Cara menegosiasikan gaji dengan percaya diri tanpa terkesan berlebihan.', 'Mualim II', 'Salary Guide'],
            ['personal-branding-pelaut-profesional', 'Cara Membangun Personal Branding sebagai Pelaut Profesional', 'Manfaatkan media sosial dan portofolio buat menonjol di industri pelayaran.', 'Mualim I', 'Personal Branding'],
            ['kapal-niaga-vs-kapal-pesiar', 'Perbedaan Kerja di Kapal Niaga vs Kapal Pesiar', 'Kenali plus minus masing-masing sebelum menentukan jalur karier.', 'Captain', 'Career Path'],
        ];

        foreach ($items as $i => [$slug, $title, $excerpt, $stage, $topic]) {
            $this->article('career', $slug,
                $this->attrs($title, $excerpt, 10 + $i, 'Unduh Panduan Terkait (PDF)', $i + 1),
                ['career_stage' => $stage, 'topic' => $topic]
            );
        }
    }

    private function seedGuide(): void
    {
        $this->article('guide', 'mengenal-sertifikat-stcw',
            $this->attrs('Mengenal Sertifikat STCW untuk Pelaut', 'Penjelasan dasar tentang sertifikat STCW dan kenapa penting buat pelaut.', 2, 'Unduh Ringkasan Ketentuan STCW (PDF)', 0),
            ['certificate_code' => 'STCW', 'applicable_rank' => 'Semua Rank']
        );

        $items = [
            ['panduan-sertifikat-bst', 'Panduan Lengkap Sertifikat BST (Basic Safety Training)', 'Apa saja materi BST dan kenapa wajib dimiliki sebelum naik kapal pertama kali.', 'BST', 'Kadet'],
            ['memahami-sistem-navigasi-ecdis', 'Memahami Sistem Navigasi ECDIS untuk Perwira Dek', 'Dasar-dasar penggunaan ECDIS dalam operasi navigasi modern.', 'ECDIS', 'Deck Officer'],
            ['prosedur-keselamatan-di-atas-kapal', 'Prosedur Keselamatan di Atas Kapal yang Wajib Diketahui', 'Rangkuman SOP keselamatan dasar untuk seluruh awak kapal.', 'ISM Code', 'Semua Rank'],
            ['mengenal-coc-certificate-of-competency', 'Apa Itu COC (Certificate of Competency) dan Cara Mendapatkannya', 'Syarat dan tahapan memperoleh sertifikat kompetensi pelaut.', 'COC', 'Perwira'],
            ['panduan-dasar-bongkar-muat-kontainer', 'Panduan Dasar Bongkar Muat Kapal Kontainer', 'Proses dan istilah penting dalam operasi bongkar muat peti kemas.', 'IMDG Code', 'Deck Officer'],
        ];

        foreach ($items as $i => [$slug, $title, $excerpt, $code, $rank]) {
            $this->article('guide', $slug,
                $this->attrs($title, $excerpt, 20 + $i, 'Unduh Ringkasan Terkait (PDF)', $i + 1),
                ['certificate_code' => $code, 'applicable_rank' => $rank]
            );
        }
    }

    private function seedEducation(): void
    {
        // Tanggal disimpan sebagai teks Y-m-d (field berjenis "Tanggal").
        $this->article('education', 'beasiswa-pelayaran-2026',
            $this->attrs('Beasiswa Pelayaran 2026 dari Kemenhub', 'Informasi pendaftaran beasiswa pelayaran tahun 2026.', 3, 'Unduh Formulir Pendaftaran Beasiswa (PDF)', 0),
            [
                'provider' => 'Kementerian Perhubungan',
                'deadline' => now()->addMonths(2)->toDateString(),
                'funding_amount' => 'Penuh (SPP + biaya hidup)',
                'application_url' => 'https://beasiswa.dephub.go.id',
            ]
        );

        // Semua entri butuh batas pendaftaran (field wajib), jadi topiknya yang memang punya deadline.
        $items = [
            ['beasiswa-pip-semarang-2026', 'Beasiswa Pelayaran dari PIP Semarang 2026', 'PIP Semarang membuka pendaftaran beasiswa untuk calon taruna baru.', 'PIP Semarang', 1, 'Sebagian (SPP)', 'https://pip-semarang.ac.id'],
            ['beasiswa-ikatan-dinas-kemenhub', 'Beasiswa Ikatan Dinas Kemenhub untuk Taruna Pelayaran', 'Program beasiswa penuh dengan ikatan dinas setelah lulus.', 'Kementerian Perhubungan', 3, 'Penuh + Ikatan Dinas', 'https://beasiswa.dephub.go.id/ikatan-dinas'],
            ['pendaftaran-stip-jakarta', 'Pendaftaran STIP Jakarta Tahun Ajaran Baru', 'Syarat dan jadwal pendaftaran STIP Jakarta tahun ini.', 'STIP Jakarta', 2, null, 'https://stipjakarta.ac.id'],
            ['beasiswa-lpdp-kemaritiman', 'Beasiswa LPDP untuk Studi Kemaritiman di Luar Negeri', 'Daftar program beasiswa internasional untuk studi kemaritiman.', 'LPDP', 5, 'Penuh', 'https://lpdp.kemenkeu.go.id'],
            ['beasiswa-yayasan-sampoerna-anak-pelaut', 'Beasiswa Yayasan Sampoerna untuk Anak Pelaut', 'Program beasiswa pendidikan khusus untuk anak dari keluarga pelaut.', 'Yayasan Sampoerna', 4, 'Sebagian', 'https://sampoernafoundation.org'],
        ];

        foreach ($items as $i => [$slug, $title, $excerpt, $provider, $months, $funding, $url]) {
            $this->article('education', $slug,
                $this->attrs($title, $excerpt, 30 + $i, 'Unduh Info Selengkapnya (PDF)', $i + 1),
                [
                    'provider' => $provider,
                    'deadline' => now()->addMonths($months)->toDateString(),
                    'funding_amount' => $funding,
                    'application_url' => $url,
                ]
            );
        }
    }

    private function seedJobs(): void
    {
        // Pilihan "Tipe pekerjaan" mengikuti daftar di field: Full-time, Part-time, Kontrak, Magang.
        $this->article('jobs', 'lowongan-deck-officer-pt-pelni',
            $this->attrs('Lowongan Deck Officer — PT Pelni', 'PT Pelni membuka lowongan Deck Officer untuk armada domestik.', 4, 'Unduh Deskripsi Pekerjaan Lengkap (PDF)', 0),
            [
                'company_name' => 'PT Pelni',
                'location' => 'Jakarta',
                'apply_url' => 'https://karir.pelni.co.id',
                'salary_range' => 'Rp8.000.000 - Rp12.000.000',
                'job_type' => 'Full-time',
            ]
        );

        $items = [
            ['lowongan-chief-engineer-meratus', 'Lowongan Chief Engineer — PT Meratus Line', 'Meratus Line mencari Chief Engineer berpengalaman untuk kapal kontainer.', 'PT Meratus Line', 'Surabaya', 'https://karir.meratusline.com', 'Rp15.000.000 - Rp20.000.000', 'Full-time'],
            ['lowongan-kadet-samudera-indonesia', 'Lowongan Kadet Pelayaran — PT Samudera Indonesia', 'Program kadet untuk lulusan baru taruna pelayaran.', 'PT Samudera Indonesia', 'Jakarta', 'https://karir.samudera.id', 'Sesuai ketentuan program kadet', 'Magang'],
            ['lowongan-second-officer-maersk', 'Lowongan Second Officer — Maersk Indonesia', 'Maersk membuka posisi Second Officer untuk armada internasional.', 'Maersk Indonesia', 'Jakarta', 'https://careers.maersk.com', 'USD 2.500 - USD 3.200', 'Kontrak'],
            ['lowongan-bosun-djakarta-lloyd', 'Lowongan Bosun — PT Djakarta Lloyd', 'Dibutuhkan Bosun berpengalaman untuk kapal kargo domestik.', 'PT Djakarta Lloyd', 'Jakarta', 'https://djakartalloyd.co.id/karir', 'Rp6.000.000 - Rp8.000.000', 'Kontrak'],
            ['lowongan-crewing-officer-pelindo', 'Lowongan Crewing Officer — PT Pelindo', 'Posisi darat untuk mengelola penempatan awak kapal.', 'PT Pelindo', 'Jakarta', 'https://karir.pelindo.co.id', 'Rp7.000.000 - Rp10.000.000', 'Full-time'],
        ];

        foreach ($items as $i => [$slug, $title, $excerpt, $company, $location, $url, $salary, $type]) {
            $this->article('jobs', $slug,
                $this->attrs($title, $excerpt, 40 + $i, 'Unduh Deskripsi Pekerjaan Lengkap (PDF)', $i + 1),
                [
                    'company_name' => $company,
                    'location' => $location,
                    'apply_url' => $url,
                    'salary_range' => $salary,
                    'job_type' => $type,
                ]
            );
        }
    }

    private function seedResources(): void
    {
        // Field "file" menyimpan path di disk publik. File contoh ini belum ada fisiknya, jadi hanya untuk tes tampilan.
        $this->article('resources', 'template-cv-pelaut-siap-pakai',
            $this->attrs('Template CV Pelaut Siap Pakai', 'Unduh template CV pelaut dalam format Word, tinggal isi.', 5, 'Unduh Template CV Pelaut (DOCX)', 0),
            ['file' => 'resources/template-cv-pelaut.docx']
        );

        $items = [
            ['checklist-dokumen-sebelum-naik-kapal', 'Checklist Dokumen Wajib Sebelum Naik Kapal', 'Daftar dokumen yang wajib disiapkan sebelum sign on.', 'resources/checklist-dokumen-naik-kapal.pdf'],
            ['template-surat-lamaran-pelaut', 'Template Surat Lamaran Kerja Pelaut', 'Contoh surat lamaran yang bisa langsung disesuaikan.', 'resources/template-surat-lamaran-pelaut.docx'],
            ['contoh-logbook-pelaut', 'Contoh Logbook Pelaut yang Benar', 'Panduan dan contoh pengisian logbook sesuai standar.', 'resources/contoh-logbook-pelaut.pdf'],
            ['template-laporan-praktek-laut', 'Template Laporan Praktek Laut (Prala)', 'Format laporan Prala siap pakai untuk taruna.', 'resources/template-laporan-prala.docx'],
            ['panduan-cv-ats-friendly-pelaut', 'Panduan Format CV ATS-Friendly untuk Pelaut', 'Tips format CV supaya lolos sistem seleksi otomatis (ATS).', 'resources/panduan-cv-ats-pelaut.pdf'],
        ];

        foreach ($items as $i => [$slug, $title, $excerpt, $path]) {
            $this->article('resources', $slug,
                $this->attrs($title, $excerpt, 50 + $i, 'Unduh ' . $title, $i + 1),
                ['file' => $path]
            );
        }
    }
}