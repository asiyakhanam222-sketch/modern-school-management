<?php

use App\Http\Controllers\FeeDiscountAdjustmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance/discount-adjustments/{enrollment}')->where(['enrollment'=>'[0-9]+'])->group(function () {
    Route::get('/',[FeeDiscountAdjustmentController::class,'index']);
    Route::post('{deposit}/{invoice}/apply',[FeeDiscountAdjustmentController::class,'apply'])->whereNumber('deposit')->whereNumber('invoice');
    Route::post('{deposit}/{invoice}/reverse',[FeeDiscountAdjustmentController::class,'reverse'])->whereNumber('deposit')->whereNumber('invoice');
});
