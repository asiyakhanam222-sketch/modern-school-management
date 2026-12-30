<?php

use App\Http\Controllers\ExpenseWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('expense-workspace')->controller(ExpenseWorkspaceController::class)->group(function(){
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

Route::prefix('finance')->controller(ExpenseWorkspaceController::class)->group(function(){
    Route::get('expense-search','search');
    Route::get('expenses','index');
    Route::post('expenses','store');
    Route::patch('expenses','update');
    Route::delete('expenses','destroy');
    Route::get('expenses/attachment','download');
    Route::get('expense-heads','heads');
    Route::post('expense-heads','createHead');
    Route::patch('expense-heads','updateHead');
    Route::delete('expense-heads','deleteHead');
});
