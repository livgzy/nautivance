<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // User::factory()->create([
        //     'name' => 'Admin',
        //     'email' => 'admin@example.com',
        // ]);

        $this->call([
            UserSeeder::class,      
            CategorySeeder::class,  
            CategoryFieldPresetSeeder::class,  
            ArticleSeeder::class,  
            // ArticleCustomSeeder::class,  
            FeaturedSeeder::class,  
            ChatbotSeeder::class,  
            // TrendingTopicSeeder::class,  
        ]);
    }
}
