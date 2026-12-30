<?php

use App\Http\Controllers\IncomeWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('income-workspace')->controller(IncomeWorkspaceController::class)->group(function(){
    Route::get('records','index');
    Route::get('search','search');
    Route::get('heads/export/{format}','exportHeads')->whereIn('format',['pdf','xlsx','csv']);
    Route::get('{mode}/export/{format}','export')->whereIn('mode',['records','search'])->whereIn('format',['pdf','xlsx','csv']);
    Route::post('records','store');
    Route::patch('records','update');
    Route::delete('records','destroy');
    Route::get('records/attachment','download');
    Route::get('heads','heads');
    Route::post('heads','createHead');
    Route::patch('heads','updateHead');
    Route::delete('heads','deleteHead');
});

Route::prefix('finance')->controller(IncomeWorkspaceController::class)->group(function(){
    Route::get('income-search','search');
    Route::get('income','index');
    Route::post('income','store');
    Route::patch('income','update');
    Route::delete('income','destroy');
    Route::get('income/attachment','download');
    Route::get('income-heads','heads');
    Route::post('income-heads','createHead');
    Route::patch('income-heads','updateHead');
    Route::delete('income-heads','deleteHead');
});
