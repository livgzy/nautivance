<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = ['name', 'slug', 'description','field_schema', 'is_featured', 'featured_order'];

    protected $casts = [
        'field_schema' => 'array',
    ];

    public function articles()
    {
        return $this->hasMany(Article::class);
    }
}
