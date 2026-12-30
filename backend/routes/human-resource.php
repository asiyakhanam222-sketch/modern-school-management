<?php
use App\Http\Controllers\HumanResourceController;
use Illuminate\Support\Facades\Route;
Route::prefix('hr/workspace')->controller(HumanResourceController::class)->group(function(){
    Route::get('attendance/roster','roster');
    Route::post('attendance/roster','saveRoster');
    Route::get('staff/history','history');
    Route::match(['post','patch','delete'],'staff/timeline','timeline');
    Route::get('staff/timeline-document','timelineDocument');
    Route::get('{key}/export/{format}','export')->whereIn('format',['pdf','xlsx']);
    Route::get('{key}/attachment','attachment');
    Route::get('{key}','index');
    Route::match(['post','patch','delete'],'{key}','change');
});