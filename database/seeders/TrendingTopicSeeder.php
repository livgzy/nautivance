<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\TrendingTopic;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;


class TrendingTopicSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $topics = [
            ['name' => 'Selat Hormuz', 'slug' => 'selat-hormuz', 'description' => 'berita terkini terkait Selat Hormuz'],
            ['name' => 'Beasiswa & Pendidikan Pelaut', 'slug' => 'beasiswa-pelaut', 'description' => 'Peluang studi dan beasiswa maritim yang sedang dibuka.'],
            ['name' => 'Lowongan & Job Fair', 'slug' => 'lowongan-job-fair', 'description' => 'Lowongan dan bursa kerja pelayaran terbaru.'],
        ];

        $articleIds = Article::where('status', 'published')
            ->latest('published_at')
            ->limit(count($topics) * 3)
            ->pluck('id')
            ->all();

        foreach ($topics as $i => $data) {
            $topic = TrendingTopic::updateOrCreate(
                ['slug' => $data['slug']],
                $data + ['sort_order' => $i + 1]
            );

            // sync() dengan sort_order: urutan artikel = urutan di array.
            $sync = [];
            foreach (array_slice($articleIds, $i * 3, 3) as $pos => $id) {
                $sync[$id] = ['sort_order' => $pos + 1];
            }

            $topic->articles()->sync($sync);
        }
    }
}
