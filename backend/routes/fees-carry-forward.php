<?php

use App\Http\Controllers\FeeCarryForwardController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance/carry-forward')->controller(FeeCarryForwardController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('{id}/reverse', 'reverse')->whereNumber('id');
});
