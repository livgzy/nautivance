<?php

use App\Http\Controllers\MediaUploadController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::livewire('/', 'pages::user.home')->name('home');
Route::livewire('/category/{category:slug}', 'pages::user.articles')->name('category.show');
Route::livewire('/search', 'pages::user.search')->name('search');
Route::livewire('/article/{article:slug}', 'pages::user.article')->name('article.show');
Route::livewire('/about-us', 'pages::user.about-me')->name('about-me');

Route::post('/logout', [UserController::class, 'logout'])->name('logout');
Route::livewire('/admin/login', 'pages::admin.login')->middleware('guest')->name('login');

Route::middleware(['admin', 'auth'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('/dashboard', 'pages::admin.dashboard')->name('dashboard');
    Route::livewire('/dashboard/article', 'pages::admin.article')->name('articles.index');
    // Route::livewire('/artikel/{article:slug}', 'pages::admin.show-article')->name('articles.show');
    Route::livewire('/dashboard/article/add', 'pages::admin.add-article')->name('articles.add');
    Route::livewire('/dashboard/article/{article:slug}/edit', 'pages::admin.edit-article')->name('articles.edit');
    Route::livewire('/dashboard/categories', 'pages::admin.categories')->name('categories.index');
    Route::livewire('/dashboard/chatbot', 'pages::admin.chatbot')->name('chatbot.index');
    Route::post('/media/upload', [MediaUploadController::class, 'store'])->name('media.upload')->middleware('throttle:20,1');
    Route::livewire('/featured', 'pages::admin.home-settings')->name('featured.index');
});