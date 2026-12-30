<?php

use App\Http\Controllers\FeeProcessingController;
use Illuminate\Support\Facades\Route;

Route::get('finance-collection/students/{enrollment}/processing',[FeeProcessingController::class,'index'])->whereNumber('enrollment');
