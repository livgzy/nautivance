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
        // Schema::create('article_education', function (Blueprint $table) {
        //     // $table->id();
        //     $table->foreignId('article_id')->primary()->constrained()->cascadeOnDelete();
        //     $table->string('provider')->nullable();
        //     $table->date('deadline')->nullable();
        //     $table->string('funding_amount')->nullable();
        //     $table->string('application_url')->nullable();
        //     $table->timestamps();
        // });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_education');
    }
};
