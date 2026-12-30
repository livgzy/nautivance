<?php

use App\Http\Controllers\ArticleFileController;
use App\Http\Controllers\MediaUploadController;
use App\Http\Controllers\MidtransNotificationController;
use App\Http\Controllers\PremiumFileController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::livewire('/', 'pages::user.home')->name('home');
Route::livewire('/category/{category:slug}', 'pages::user.articles')->name('category.show');
Route::livewire('/categories', 'pages::user.categories')->name('categories.index');
Route::livewire('/search', 'pages::user.search')->name('search');
Route::livewire('/article/{article:slug}', 'pages::user.article')->name('article.show');
Route::livewire('/about-us', 'pages::user.about-me')->name('about-us');
Route::get('/pratinjau/{article:slug}/{key}', [\App\Http\Controllers\PremiumFileController::class, 'preview'])->name('premium.preview');
Route::post('/midtrans/notification', MidtransNotificationController::class)->name('midtrans.notification');
Route::livewire('/pesanan/{order:access_token}', 'pages::user.order')->name('order.show');
Route::get('/pesanan/{order:access_token}/unduh/{key}', [PremiumFileController::class, 'download'])->middleware('throttle:20,1')->name('order.download');

Route::middleware('guest')->group(function () {
    Route::livewire('/admin/forgot-password', 'pages::admin.forgot-password')->name('password.request');
    Route::livewire('/admin/reset-password/{token}', 'pages::admin.reset-password')->name('password.reset');
});

Route::post('/logout', [UserController::class, 'logout'])->name('logout');
Route::livewire('/admin/login', 'pages::admin.login')->middleware('guest')->name('login');

Route::middleware(['admin', 'auth'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('/dashboard', 'pages::admin.dashboard')->name('dashboard');
    Route::livewire('/dashboard/article', 'pages::admin.article')->name('articles.index');
    Route::livewire('/dashboard/article/add', 'pages::admin.add-article')->name('articles.add');
    Route::livewire('/dashboard/article/{article:slug}/edit', 'pages::admin.edit-article')->name('articles.edit');
    Route::livewire('/dashboard/categories', 'pages::admin.categories')->name('categories.index');
    Route::livewire('/dashboard/chatbot', 'pages::admin.chatbot')->name('chatbot.index');
    Route::post('/media/upload', [MediaUploadController::class, 'store'])->name('media.upload')->middleware('throttle:20,1');
    Route::livewire('/featured', 'pages::admin.home-settings')->name('featured.index');
    Route::livewire('/dashboard/monetasasi', 'pages::admin.products')->name('products.index');
    Route::livewire('/dashboard/order', 'pages::admin.orders')->name('orders.index');
    Route::get('/artikel/{article:slug}/berkas/{key}', [ArticleFileController::class, 'show'])->name('articles.file');
    Route::livewire('/admin/dashboard/profile', 'pages::admin.profile')->name('profile');
    // Route::livewire('/artikel/{article:slug}', 'pages::admin.show-article')->name('articles.show');
});