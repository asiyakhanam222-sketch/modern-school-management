<?php

use App\Http\Controllers\StudentCampusController;
use Illuminate\Support\Facades\Route;

Route::controller(StudentCampusController::class)->group(function () {
    Route::get('student-campus/options', 'options');
    Route::get('students/{student}/campus/{enrollment}', 'show')->whereNumber(['student', 'enrollment']);
    Route::patch('students/{student}/campus/{enrollment}', 'update')->whereNumber(['student', 'enrollment']);
});
