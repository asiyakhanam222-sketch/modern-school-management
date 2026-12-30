<?php
use App\Http\Controllers\LessonPlanController;
use Illuminate\Support\Facades\Route;
Route::prefix('lesson-plan')->controller(LessonPlanController::class)->group(function(){
 Route::get('week','week');
 Route::get('choices','choices');
 Route::get('topic-choices','topicChoices');
 Route::match(['get','post','patch','delete'],'plan','plan');
 Route::get('download','download');
 Route::match(['get','post','delete'],'comments','comments');
 Route::patch('status','status');
 Route::post('copy','copy');
 Route::get('export/{kind}/{format}','export')->whereIn('kind',['lessons','topics','status','week'])->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,lesson-export');
 Route::post('{kind}/bulk-delete','bulk')->whereIn('kind',['lessons','topics']);
 Route::get('{kind}','list')->whereIn('kind',['lessons','topics','status','copy']);
 Route::match(['post','patch','delete'],'{kind}','change')->whereIn('kind',['lessons','topics']);
});


