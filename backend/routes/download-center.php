<?php
use App\Http\Controllers\DownloadCenterController;
use Illuminate\Support\Facades\Route;
Route::prefix('download-center')->controller(DownloadCenterController::class)->group(function(){
 Route::get('file','download');
 Route::get('preview','preview');
 Route::delete('uploads/bulk','bulkDelete')->middleware('throttle:20,1,downloads');
 Route::get('{mode}/export/{format}','export')->whereIn('format',['pdf','xlsx']);
 Route::get('{mode}','index');
 Route::match(['post','patch','delete'],'{mode}','change')->middleware('throttle:20,1,downloads');
});