<?php
use App\Http\Controllers\AnnualCalendarController;
use Illuminate\Support\Facades\Route;
Route::prefix('annual-calendar')->controller(AnnualCalendarController::class)->group(function(){
 Route::get('{kind}/export/{format}','export')->whereIn('kind',['events','types'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,calendar-export');
 Route::get('{kind}','index')->whereIn('kind',['events','types']);
 Route::match(['post','patch','delete'],'{kind}','change')->whereIn('kind',['events','types']);
});

