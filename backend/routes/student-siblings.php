<?php

use App\Http\Controllers\StudentFamilyController;
use Illuminate\Support\Facades\Route;

Route::get('students/sibling-options',[StudentFamilyController::class,'candidateOptions']);
Route::get('students/sibling-candidates',[StudentFamilyController::class,'candidates']);
Route::get('students/{id}/family',[StudentFamilyController::class,'show'])->whereNumber('id');
Route::post('students/{id}/family/link',[StudentFamilyController::class,'link'])->whereNumber('id');
Route::post('students/{id}/family/unlink',[StudentFamilyController::class,'unlink'])->whereNumber('id');
Route::post('students/{id}/family/portal/{portal}',[StudentFamilyController::class,'provision'])->whereNumber('id')->whereIn('portal',['student','parent']);
