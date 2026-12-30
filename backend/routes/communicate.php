<?php
use App\Http\Controllers\CommunicateController;
use Illuminate\Support\Facades\Route;
Route::prefix('communicate/workspace')->controller(CommunicateController::class)->group(function(){
 Route::get('{mode}/attachment','attachment');
 Route::get('{mode}/export/{format}','export')->whereIn('format',['pdf','xlsx']);
 Route::get('{mode}','index');
 Route::match(['post','patch','delete'],'{mode}','change')->middleware('throttle:15,1,communicate');
});