<?php
use App\Http\Controllers\LibraryController;
use Illuminate\Support\Facades\Route;
Route::prefix('library')->controller(LibraryController::class)->group(function(){
    Route::post('import','import');
    Route::get('issues/detail','detail');
    Route::post('issues/issue','issue');
    Route::post('issues/return','returnBook');
    Route::match(['post','delete'],'membership/{mode}','membership')->whereIn('mode',['students','staff']);
    Route::match(['post','patch','delete'],'books','bookChange');
    Route::get('{mode}/export/{format}','export')->whereIn('mode',['books','issues','students','staff','my-loans'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,library-export');
    Route::get('{mode}','index')->whereIn('mode',['books','issues','students','staff','my-loans']);
});
