<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'is_featured', 'featured_order'];

    public function articles()
    {
        return $this->hasMany(Article::class);
    }
}
