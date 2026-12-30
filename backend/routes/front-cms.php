<?php

use App\Http\Controllers\FrontCmsController;
use App\Http\Controllers\FrontCmsMenuController;
use Illuminate\Support\Facades\Route;

Route::prefix('front-cms')->group(function () {
    Route::controller(FrontCmsController::class)->group(function () {
        Route::get('content/{kind}', 'contents')->whereIn('kind', ['events', 'gallery', 'news', 'pages']);
        Route::post('content/{kind}', 'saveContent')->whereIn('kind', ['events', 'gallery', 'news', 'pages']);
        Route::delete('content/{kind}', 'deleteContent')->whereIn('kind', ['events', 'gallery', 'news', 'pages']);
        Route::get('media', 'media');
        Route::post('media/upload', 'upload')->middleware('throttle:20,1,cms-upload');
        Route::post('media/video', 'addVideo');
        Route::get('media/file', 'file');
        Route::delete('media', 'deleteMedia');
        Route::get('banners', 'banners');
        Route::post('banners', 'addBanner');
        Route::delete('banners', 'removeBanner');
    });
    Route::controller(FrontCmsMenuController::class)->group(function () {
        Route::get('menus', 'index');
        Route::post('menus', 'saveMenu');
        Route::delete('menus', 'deleteMenu');
        Route::post('menus/items', 'saveItem');
        Route::delete('menus/items', 'deleteItem');
        Route::post('menus/reorder', 'reorder');
    });
});
