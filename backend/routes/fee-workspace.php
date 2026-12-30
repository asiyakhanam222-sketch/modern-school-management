<?php

use App\Http\Controllers\FeeWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::post('fee-workspace/references',[FeeWorkspaceController::class,'references']);
Route::post('fee-workspace/export',[FeeWorkspaceController::class,'export'])->middleware('throttle:20,1,report-export');
Route::match(['get','post','patch','delete'],'fee-workspace/{action}',[FeeWorkspaceController::class,'dispatch'])->where('action','[a-z-]+');
