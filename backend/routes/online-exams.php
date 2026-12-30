<?php
use App\Http\Controllers\OnlineExamController;
use Illuminate\Support\Facades\Route;

Route::prefix('online-exams')->controller(OnlineExamController::class)->group(function(){
    Route::get('questions','questions');
    Route::get('export/{kind}/{format}','export')->whereIn('kind',['questions','exams','results','paper','assignments'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,online-exam-export');
    Route::match(['post','patch','delete'],'questions','writeQuestion');
    Route::post('questions/bulk-delete','bulkDelete');
    Route::post('questions/import','import');
    Route::get('exams','exams');
    Route::match(['post','patch','delete'],'exams','writeExam');
    Route::get('exam-questions','examQuestions');
    Route::match(['post','patch','delete'],'exam-questions','writeExamQuestion');
    Route::get('assignments','assignments');
    Route::post('assignments','assign');
    Route::get('results','results');
    Route::get('review','review');
    Route::patch('grade','grade');
    Route::post('rank','rank');
    Route::get('staff-attachment','staffAttachment');
    Route::get('portal','portal');
    Route::post('portal/start','start');
    Route::get('portal/attempt','attempt');
    Route::post('portal/save','save');
    Route::post('portal/submit','submit');
    Route::post('portal/attachment','upload')->middleware('throttle:15,1,exam-upload');
    Route::get('portal/attachment','attachment');
});



