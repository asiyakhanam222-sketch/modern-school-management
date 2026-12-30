<?php
use App\Http\Controllers\StudentCvController;
use Illuminate\Support\Facades\Route;
Route::prefix('student-cv')->controller(StudentCvController::class)->group(function(){
    Route::get('students','index');
    Route::get('detail','detail');
    Route::get('photo','photoFile');
    Route::post('other','other');
    Route::get('settings','settings');
    Route::post('settings','saveSettings');
    Route::get('download','download')->middleware('throttle:30,1,student-cv-download');
    Route::get('portal-status','portalStatus');
    Route::get('portal-download','portalDownload')->middleware('throttle:15,1,student-cv-portal');
    Route::match(['post','delete'],'{group}','change')->whereIn('group',['work','education','skills','references']);
});
