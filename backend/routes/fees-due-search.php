<?php

use App\Http\Controllers\DueFeeSearchController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance/due-search')->controller(DueFeeSearchController::class)->group(function () {
    Route::get('options','options');
    Route::post('/','index');
    Route::post('export/{format}','export')->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,report-export');
});
