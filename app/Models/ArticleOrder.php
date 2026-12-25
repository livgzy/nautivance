<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArticleOrder extends Model
{
    public const STATUSES = ['pending', 'paid', 'failed', 'expired', 'refunded'];

    public const STATUS_LABELS = [
        'pending' => 'Menunggu pembayaran',
        'paid' => 'Lunas',
        'failed' => 'Gagal',
        'expired' => 'Kedaluwarsa',
        'refunded' => 'Dikembalikan',
    ];

    protected $fillable = [
        'code', 'access_token', 'article_id', 'article_title', 'buyer_email', 'amount',
        'status', 'payment_type', 'snap_token', 'redirect_url', 'paid_at', 'download_count',
    ];

    protected $casts = [
        'amount' => 'integer',
        'paid_at' => 'datetime',
        'download_count' => 'integer',
    ];

    // Token rahasia dan data pembayaran tidak ikut keluar kalau model diubah ke array/JSON.
    protected $hidden = ['access_token', 'snap_token', 'redirect_url'];

    public function article()
    {
        return $this->belongsTo(Article::class);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    // "ab***@gmail.com"
    public function maskedEmail(): string
    {
        [$name, $domain] = array_pad(explode('@', (string) $this->buyer_email, 2), 2, '');

        return mb_substr($name, 0, 2) . '***' . ($domain !== '' ? '@' . $domain : '');
    }
}
