<?php
use App\Http\Controllers\TransportController;
use Illuminate\Support\Facades\Route;
Route::prefix('transport')->controller(TransportController::class)->group(function(){
    $modes=['fees','pickups','routes','vehicles','assign','stops','students'];
    Route::get('students/detail','studentDetail');
    Route::get('vehicles/photo','photo');
    Route::get('{kind}/export/{format}','export')->whereIn('kind',$modes)->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,transport-export');
    Route::get('{kind}','index')->whereIn('kind',$modes);
    Route::match(['post','patch','delete'],'{kind}','change')->whereIn('kind',$modes);
});
