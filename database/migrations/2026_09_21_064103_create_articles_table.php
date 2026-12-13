<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('slug')->unique();
            $table->json('field_values')->nullable();
            $table->string('excerpt', 300);
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->longText('content');
            $table->timestamp('published_at')->nullable();
            $table->string('thumbnail')->nullable();
            $table->boolean('is_featured')->default(false)->index();
            $table->smallInteger('featured_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
};
