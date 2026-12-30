<?php
use App\Http\Controllers\HostelController;
use Illuminate\Support\Facades\Route;
Route::prefix('hostel')->controller(HostelController::class)->group(function(){
    $modes=['rooms','types','hostels'];
    Route::get('{kind}/export/{format}','export')->whereIn('kind',$modes)->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,hostel-export');
    Route::get('{kind}','index')->whereIn('kind',$modes);
    Route::match(['post','patch','delete'],'{kind}','change')->whereIn('kind',$modes);
});
