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
        // Schema::create('trending_topics', function (Blueprint $table) {
        //     $table->id();
        //     $table->string('name')->unique();
        //     $table->string('slug')->unique();
        //     $table->string('description', 500)->nullable();
        //     $table->unsignedInteger('sort_order')->default(0);
        //     // $table->boolean('is_active')->default(true)->index();
        //     // $table->timestamp('starts_at')->nullable();
        //     // $table->timestamp('ends_at')->nullable();
        //     $table->timestamps();
        // });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trending_topics');
    }
};
