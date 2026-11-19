<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrendingTopic extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'sort_order' ];

    public function articles()
    {
        return $this->belongsToMany(Article::class, 'article_trending_topic')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }
}
