<?php

use App\Http\Controllers\StudentCustomFieldsController;
use Illuminate\Support\Facades\Route;

Route::controller(StudentCustomFieldsController::class)->group(function () {
    Route::get('student-information/custom-fields/options', 'options');
    Route::get('students/{id}/custom-fields', 'show')->whereNumber('id');
    Route::patch('students/{id}/custom-fields', 'update')->whereNumber('id');
    Route::get('student-information/online-admissions/{id}/custom-fields', 'application')->whereNumber('id');
    Route::patch('student-information/online-admissions/{id}/custom-fields', 'updateApplication')->whereNumber('id');
});
