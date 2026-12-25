<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArticleProduct extends Model
{
    protected $fillable = ['article_id', 'price', 'preview_range'];

    protected $casts = [
        'price' => 'integer',
    ];

    public function article()
    {
        return $this->belongsTo(Article::class);
    }

    public static function rupiah(int|float $amount): string
    {
        return 'Rp ' . number_format((float) $amount, 0, ',', '.');
    }
}
