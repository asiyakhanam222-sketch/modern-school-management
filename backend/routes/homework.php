<?php
use App\Http\Controllers\HomeworkController;
use Illuminate\Support\Facades\Route;
Route::prefix('homework')->controller(HomeworkController::class)->group(function(){
 Route::get('file','download');
 Route::post('submit','submit');
 Route::delete('bulk','bulk');
 Route::get('{mode}/detail','detail')->whereIn('mode',['homework','daily']);
 Route::post('{mode}/evaluate','evaluate')->whereIn('mode',['homework','daily']);
 Route::get('{mode}/export/{format}','export')->whereIn('mode',['homework','daily'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,homework-export');
 Route::get('{mode}','index')->whereIn('mode',['homework','daily']);
 Route::match(['post','patch','delete'],'{mode}','change')->whereIn('mode',['homework','daily']);
});
