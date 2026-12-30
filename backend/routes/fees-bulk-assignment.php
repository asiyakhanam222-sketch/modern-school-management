<?php

use App\Http\Controllers\FeeBulkAssignmentController;
use Illuminate\Support\Facades\Route;

Route::get('finance/catalog/assign/{kind}/{id}',[FeeBulkAssignmentController::class,'index'])->whereIn('kind',['groups','discounts'])->whereNumber('id');
Route::patch('finance/catalog/assign/{kind}/{id}',[FeeBulkAssignmentController::class,'update'])->whereIn('kind',['groups','discounts'])->whereNumber('id');
