<?php

use App\Http\Controllers\CertificateController;
use App\Http\Controllers\TransferCertificateController;
use Illuminate\Support\Facades\Route;

Route::prefix('certificate')->group(function () {
    Route::prefix('templates/{kind}')->controller(CertificateController::class)->whereIn('kind', ['student-certificate', 'student-id-card', 'staff-id-card'])->group(function () {
        Route::get('/', 'templates');
        Route::post('/', 'save');
        Route::delete('/', 'destroy');
        Route::get('preview', 'preview')->middleware('throttle:30,1,certificate-preview');
        Route::get('candidates', 'candidates');
        Route::post('generate', 'generate')->middleware('throttle:20,1,certificate-generate');
    });
    Route::prefix('transfer')->controller(TransferCertificateController::class)->group(function () {
        Route::get('access', 'access');
        Route::get('settings', 'settings');
        Route::post('settings', 'saveSettings');
        Route::post('fields', 'saveFields');
        Route::get('students', 'roster');
        Route::get('prepare', 'prepare');
        Route::post('prepare', 'savePrepare');
        Route::post('issue', 'issue')->middleware('throttle:15,1,transfer-issue');
        Route::get('verify', 'verify')->middleware('throttle:30,1,transfer-verify');
    });
});
