<?php

use App\Http\Controllers\AlumniController;
use Illuminate\Support\Facades\Route;

Route::prefix('alumni')->controller(AlumniController::class)->group(function () {
    Route::get('events/calendar', 'calendar');
    Route::get('{kind}', 'index')->whereIn('kind', ['students', 'events']);
    Route::get('{kind}/photo', 'photo')->whereIn('kind', ['students', 'events']);
    Route::get('{kind}/export/{format}', 'export')->whereIn('kind', ['students', 'events'])->whereIn('format', ['pdf', 'xlsx']);
    Route::match(['post', 'delete'], 'students', 'saveStudent')->middleware('throttle:30,1,alumni');
    Route::match(['post', 'delete'], 'events', 'saveEvent')->middleware('throttle:15,1,alumni-events');
});
