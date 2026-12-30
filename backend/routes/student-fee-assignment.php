<?php

use App\Http\Controllers\StudentFeeAssignmentController;
use Illuminate\Support\Facades\Route;

Route::get('student-information/fee-assignment/options', [StudentFeeAssignmentController::class, 'options']);
Route::get('student-information/fee-assignment/{student}/{enrollment}', [StudentFeeAssignmentController::class, 'show'])->whereNumber(['student', 'enrollment']);
Route::patch('student-information/fee-assignment/{student}/{enrollment}', [StudentFeeAssignmentController::class, 'update'])->whereNumber(['student', 'enrollment']);
