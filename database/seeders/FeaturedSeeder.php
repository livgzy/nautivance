<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Article;
use App\Models\Category;

class FeaturedSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */

     private const FEATURED_CATEGORIES = ['career', 'guide', 'education', 'jobs', 'events'];
 
    private const FEATURED_ARTICLES = 6;
    public function run(): void
    {
        Category::query()->update(['is_featured' => false, 'featured_order' => 0]);
        Article::query()->update(['is_featured' => false, 'featured_order' => 0]);
 
        foreach (self::FEATURED_CATEGORIES as $i => $slug) {
            Category::where('slug', $slug)->update([
                'is_featured' => true,
                'featured_order' => $i + 1,
            ]);
        }
 
        // Artikel unggulan: yang published dan terbaru, tapi tidak lebih dari 2 per kategori
        // supaya home tidak didominasi satu kategori.
        $perCategory = [];
        $order = 1;
 
        $candidates = Article::where('status', 'published')
            ->latest('published_at')
            ->get(['id', 'category_id']);
 
        foreach ($candidates as $article) {
            if ($order > self::FEATURED_ARTICLES) {
                break;
            }
            if (($perCategory[$article->category_id] ?? 0) >= 2) {
                continue;
            }
 
            Article::whereKey($article->id)->update([
                'is_featured' => true,
                'featured_order' => $order++,
            ]);
 
            $perCategory[$article->category_id] = ($perCategory[$article->category_id] ?? 0) + 1;
        }
    }
}
