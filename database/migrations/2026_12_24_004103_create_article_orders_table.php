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
        Schema::create('article_orders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();          // order_id yang dikirim ke Midtrans
            $table->string('access_token', 64)->unique();  // kunci rahasia di link halaman pesanan dan unduhan
            // Artikel dihapus -> pesanan tetap ada sebagai catatan penjualan.
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('article_title');               // salinan judul saat membeli
            $table->string('buyer_email');
            $table->unsignedInteger('amount');             // rupiah, diambil dari database saat pesanan dibuat
            $table->string('status', 20)->default('pending')->index(); // pending, paid, failed, expired, refunded
            $table->string('payment_type', 50)->nullable();
            $table->string('snap_token')->nullable();
            $table->text('redirect_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamps();
            $table->index(['article_id', 'buyer_email']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_orders');
    }
};
