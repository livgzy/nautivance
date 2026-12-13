<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArticleCustom extends Model
{
    protected $primaryKey = 'article_id';
    public $incrementing = false;
    protected $keyType = 'int';

    protected $fillable = [
        'article_id', 'name', 'custom_fields',
    ];

    protected $casts = [
        'custom_fields' => 'array',
    ];

    public function article()
    {
        return $this->belongsTo(Article::class);
    }
}
