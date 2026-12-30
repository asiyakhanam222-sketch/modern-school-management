<?php
use App\Http\Controllers\StudentWorkspaceController;
use Illuminate\Support\Facades\Route;
Route::post('student-workspace/references',[StudentWorkspaceController::class,'references']);
Route::match(['get','post','patch','delete'],'student-workspace/{action}',[StudentWorkspaceController::class,'dispatch'])->where('action','[a-z-]+');
