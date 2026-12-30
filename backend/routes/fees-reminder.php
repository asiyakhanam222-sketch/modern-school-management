<?php

use App\Http\Controllers\FeeReminderController;
use Illuminate\Support\Facades\Route;

Route::prefix('finance/reminders')->controller(FeeReminderController::class)->group(function () {
    Route::get('/', 'index');
    Route::patch('/', 'update');
    Route::post('initialize', 'initialize');
    Route::get('preview', 'preview');
    Route::get('automation', 'automation');
    Route::patch('automation', 'configureAutomation');
});
