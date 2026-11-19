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
        // Schema::create('article_trending_topic', function (Blueprint $table) {
        //     $table->foreignId('article_id')->constrained()->cascadeOnDelete();
        //     $table->foreignId('trending_topic_id')->constrained()->cascadeOnDelete();
        //     $table->unsignedInteger('sort_order')->default(0);
        //     $table->primary(['article_id', 'trending_topic_id']);
        //     $table->index(['trending_topic_id', 'sort_order']);
        // });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_trending_topic');
    }
};
