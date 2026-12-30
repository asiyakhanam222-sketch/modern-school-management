<?php
use App\Http\Controllers\StudentProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('students/{student}/profile/{enrollment}')->where(['student' => '[0-9]+', 'enrollment' => '[0-9]+'])->group(function () {
    Route::get('/', [StudentProfileController::class, 'show']);
    Route::post('collect', [StudentProfileController::class, 'collect']);
    Route::post('{kind}', [StudentProfileController::class, 'store'])->whereIn('kind', ['documents','timeline']);
    Route::patch('{kind}/{id}', [StudentProfileController::class, 'update'])->whereIn('kind', ['documents','timeline'])->whereNumber('id');
    Route::delete('{kind}/{id}', [StudentProfileController::class, 'destroy'])->whereIn('kind', ['documents','timeline'])->whereNumber('id');
    Route::get('{kind}/{id}/download', [StudentProfileController::class, 'download'])->whereIn('kind', ['documents','timeline'])->whereNumber('id');
});