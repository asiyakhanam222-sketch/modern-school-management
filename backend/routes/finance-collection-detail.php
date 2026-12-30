<?php

use App\Http\Controllers\FinanceCollectionDetailController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance-collection')->group(function () {
    Route::get('students',[FinanceCollectionDetailController::class,'students']);
    Route::get('students/{enrollment}',[FinanceCollectionDetailController::class,'student'])->whereNumber('enrollment');
    Route::post('students/{enrollment}/collect',[FinanceCollectionDetailController::class,'collect'])->whereNumber('enrollment');
    Route::get('receipts',[FinanceCollectionDetailController::class,'receipts']);
});