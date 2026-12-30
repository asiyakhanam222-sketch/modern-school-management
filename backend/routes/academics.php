<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Academics as A;
Route::prefix('academics')->group(function(){
 Route::prefix('workspace')->controller(A\AcademicWorkspaceController::class)->group(function(){
    Route::match(['get','post'],'context','context');
    Route::post('activate','activate');
    Route::match(['get','post'],'members','members');
    Route::match(['get','post'],'teacher-roster','teacherRoster');
    Route::get('{module}/options','options');
    Route::get('{module}/export/{format}','export')->whereIn('format',['pdf','xlsx'])->middleware('throttle:20,1,academics-export');
    Route::get('{module}','index');
    Route::match(['post','patch','delete'],'{module}','change');
 });
 Route::get('subject-groups/{id}/students',[A\StudentSubjectGroupController::class,'index'])->whereNumber('id');
 Route::post('subject-groups/{id}/students',[A\StudentSubjectGroupController::class,'save'])->whereNumber('id');
 Route::get('context',[A\SessionContextController::class,'show']);
 Route::post('context',[A\SessionContextController::class,'select']);
 Route::post('sessions/{id}/activate',[A\SessionContextController::class,'activate'])->whereNumber('id');
 Route::post('timetable/batch',[A\TimetableController::class,'batch']);
 Route::post('timings/batch',[A\ClassSectionTimeController::class,'batch']);
 foreach([
'sessions'=>A\AcademicSessionController::class,
'classes'=>A\SchoolClassController::class,
'sections'=>A\SectionController::class,
'class-sections'=>A\ClassSectionController::class,
'subjects'=>A\SubjectController::class,
'subject-groups'=>A\SubjectGroupController::class,
'group-assignments'=>A\GroupAssignmentController::class,
'class-teachers'=>A\ClassTeacherController::class,
'timetable'=>A\TimetableController::class,
'teacher-timetable'=>A\TeacherTimetableController::class,
'timings'=>A\ClassSectionTimeController::class,
'promotions'=>A\PromotionController::class,
 ] as $path=>$controller){
 Route::get("$path/options",[$controller,'options']);
 Route::get($path,[$controller,'index']);
 Route::get("$path/{id}",[$controller,'show'])->whereNumber('id');
 if($path==='teacher-timetable')continue;
 Route::post($path,[$controller,'store']);
 if($path==='promotions')continue;
 Route::match(['put','patch'],"$path/{id}",[$controller,'update'])->whereNumber('id');
 Route::delete("$path/{id}",[$controller,'destroy'])->whereNumber('id');
 }
});

