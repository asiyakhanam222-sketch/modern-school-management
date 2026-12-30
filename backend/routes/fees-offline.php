<?php

use App\Http\Controllers\OfflineBankPaymentController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance/offline-payments')->controller(OfflineBankPaymentController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show')->whereNumber('id');
    Route::get('{id}/proof', 'download')->whereNumber('id');
    Route::patch('{id}', 'review')->whereNumber('id');
});

Route::post('finance/collect/transport', [\App\Http\Controllers\TransportFeePaymentController::class, 'store']);
