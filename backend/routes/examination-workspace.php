<?php

use App\Http\Controllers\ExaminationWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('exams')->controller(ExaminationWorkspaceController::class)->group(function(){
    $keys=['groups','exams','papers','candidates','marks','grades','divisions'];
    Route::get('export/{key}/{format}','export')->whereIn('key',[...$keys,'results'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,exam-export');
    Route::get('{key}','index')->whereIn('key',$keys);
    Route::post('{key}','store')->whereIn('key',$keys);
    Route::patch('{key}','update')->whereIn('key',$keys);
    Route::delete('{key}','destroy')->whereIn('key',$keys);
    Route::get('{mode}','results')->whereIn('mode',['results','marksheets','admitcards']);
    Route::get('mark-entry-sheet','markEntrySheet');
    Route::post('import-marks','importMarks');
    Route::post('rank','rank');
    Route::post('bulk-candidates','bulkCandidates');
    Route::post('bulk-marks','bulkMarks');
    Route::get('connections','connections');
    Route::patch('connections','saveConnections');
    Route::get('templates/{kind}','templates')->whereIn('kind',['admitcard','marksheet']);
    Route::post('templates/{kind}','storeTemplate')->whereIn('kind',['admitcard','marksheet']);
    Route::patch('templates/{kind}','updateTemplate')->whereIn('kind',['admitcard','marksheet']);
    Route::delete('templates/{kind}','deleteTemplate')->whereIn('kind',['admitcard','marksheet']);
    Route::get('templates/{kind}/preview','previewTemplate')->whereIn('kind',['admitcard','marksheet']);
    Route::post('print/{kind}','print')->whereIn('kind',['admitcard','marksheet'])->middleware('throttle:15,1,exam-print');
});
