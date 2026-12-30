<?php

use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ExaminationController;
use App\Http\Controllers\ExamResultController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FrontOfficeController;
use App\Http\Controllers\FrontOfficeOperationsController;
use App\Http\Controllers\StudentMasterController;
use App\Http\Controllers\StudentLifecycleController;
use App\Http\Controllers\OnlineStudentAdmissionController;
use App\Http\Controllers\ParentMessageController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\ReportController;
use App\Models\AnnouncementRecord;
use App\Models\ExaminationRecord;
use App\Models\FinanceRecord;
use App\Models\FrontOfficeRecord;
use App\Models\FrontOfficeEntry;
use App\Models\StudentMasterRecord;
use App\Models\PersonnelRecord;
use Illuminate\Support\Facades\Route;

$records = static function (string $path, string $controller, array $definitions) {
    Route::prefix($path)->controller($controller)->group(function () use ($definitions) {
        Route::get('{key}', 'index')->whereIn('key', array_keys($definitions));
        Route::post('{key}', 'store')->whereIn('key', array_keys($definitions));
        Route::patch('{key}/{id}', 'update')->whereIn('key', array_keys($definitions))->whereNumber('id');
        Route::delete('{key}/{id}', 'destroy')->whereIn('key', array_keys($definitions))->whereNumber('id');
    });
};
$records('student-information', StudentMasterController::class, StudentMasterRecord::definitions());
Route::prefix('student-information')->controller(StudentLifecycleController::class)->group(function () {
    Route::get('{mode}', 'index')->whereIn('mode', ['disabled', 'multi-class', 'bulk-delete']);
    Route::patch('disabled/{id}', 'status')->whereNumber('id');
    Route::patch('multi-class/{id}', 'classes')->whereNumber('id');
    Route::post('bulk-delete', 'bulkDelete');
});
Route::prefix('student-information/online-admissions')->controller(OnlineStudentAdmissionController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show')->whereNumber('id');
    Route::get('{id}/attachments/{kind}', 'attachment')->whereNumber('id');
    Route::patch('{id}', 'update')->whereNumber('id');
    Route::post('{id}/enroll', 'enroll')->whereNumber('id');
    Route::delete('{id}', 'destroy')->whereNumber('id');
});
$records('front-office', FrontOfficeController::class, FrontOfficeRecord::definitions());
Route::prefix('front-office')->controller(FrontOfficeOperationsController::class)->group(function () {
    $resources = array_keys(FrontOfficeEntry::definitions());
    Route::get('{resource}/export/{format}', 'export')
        ->whereIn('resource', [...$resources, ...array_keys(FrontOfficeRecord::definitions())])
        ->whereIn('format', ['csv', 'xlsx', 'pdf'])
        ->middleware('throttle:20,1,front-office-export');
    Route::get('enquiries/contact-match', 'contactMatch');
    Route::get('enquiries/{id}/follow-ups', 'followUps')->whereNumber('id');
    Route::post('enquiries/{id}/follow-ups', 'addFollowUp')->whereNumber('id');
    Route::delete('enquiries/{id}/follow-ups/{followUp}', 'deleteFollowUp')->whereNumber(['id', 'followUp']);
    Route::get('{resource}', 'index')->whereIn('resource', $resources);
    Route::post('{resource}', 'store')->whereIn('resource', $resources);
    Route::get('{resource}/{id}', 'show')->whereIn('resource', $resources)->whereNumber('id');
    Route::patch('{resource}/{id}', 'update')->whereIn('resource', $resources)->whereNumber('id');
    Route::delete('{resource}/{id}', 'destroy')->whereIn('resource', $resources)->whereNumber('id');
    Route::get('{resource}/{id}/attachment', 'attachment')->whereIn('resource', $resources)->whereNumber('id');
});
// Income and Expenses use opaque query references; keep other finance resources untouched.
$records('finance', FinanceController::class, array_diff_key(FinanceRecord::definitions(),array_flip(['income','income-heads','expenses','expense-heads'])));
Route::get('finance/{page}', [PaymentController::class, 'index'])->whereIn('page', ['collect', 'dues', 'history', 'collections', 'income-report', 'expense-report', 'balance']);
Route::post('finance/collect', [PaymentController::class, 'store']);
require __DIR__.'/examination-workspace.php';
Route::get('reports/examination-rank', [\App\Http\Controllers\ExaminationWorkspaceController::class, 'rankReport']);
Route::get('reports/examination-rank/export/{format}', [\App\Http\Controllers\ExaminationWorkspaceController::class, 'exportRankReport'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,examination-rank-export');

$records('hr', PersonnelController::class, PersonnelRecord::definitions());
$records('communication', AnnouncementController::class, AnnouncementRecord::definitions());
Route::get('communication/{channel}', [ParentMessageController::class, 'index'])->whereIn('channel', ['email', 'sms', 'history']);
Route::post('communication/{channel}', [ParentMessageController::class, 'store'])->whereIn('channel', ['email', 'sms'])->middleware('throttle:10,1,parent-message');
Route::get('reports/resources/{kind}', [\App\Http\Controllers\ResourceReportController::class, 'index']);
Route::get('reports/resources/{kind}/export/{format}', [\App\Http\Controllers\ResourceReportController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,resource-report-export');
Route::get('reports/detail/{kind}', [\App\Http\Controllers\DetailedReportController::class, 'index']);
Route::get('reports/detail/{kind}/export/{format}', [\App\Http\Controllers\DetailedReportController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,detailed-report-export');
Route::get('reports/{page}', [ReportController::class, 'index']);
Route::get('reports/export/{area}/{page}/{format}', [ReportController::class, 'export'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,report-export');
Route::post('finance/receipts/{deposit}/{invoice}/void',[PaymentController::class, 'cancel'])->whereNumber(['deposit', 'invoice']);

Route::get('reports/lessons/plan-detail', [\App\Http\Controllers\LessonReportController::class, 'detail']);
Route::get('reports/lessons/plan-download', [\App\Http\Controllers\LessonReportController::class, 'download']);
Route::get('reports/lessons/{kind}', [\App\Http\Controllers\LessonReportController::class, 'index'])->whereIn('kind', ['syllabus-status', 'subject-lesson']);
Route::get('reports/lessons/{kind}/export/{format}', [\App\Http\Controllers\LessonReportController::class, 'export'])->whereIn('kind', ['syllabus-status', 'subject-lesson'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,lesson-report-export');

Route::get('reports/online-exams/detail', [\App\Http\Controllers\OnlineExamReportController::class, 'detail']);
Route::get('reports/online-exams/{kind}', [\App\Http\Controllers\OnlineExamReportController::class, 'index'])->whereIn('kind', ['online-result','online-exams','online-attempt','online-rank']);
Route::get('reports/online-exams/{kind}/export/{format}', [\App\Http\Controllers\OnlineExamReportController::class, 'export'])->whereIn('kind', ['online-result','online-exams','online-attempt','online-rank'])->whereIn('format', ['pdf','xlsx'])->middleware('throttle:20,1,online-report-export');
Route::get('reports/human-resource/{kind}', [\App\Http\Controllers\HumanResourceReportController::class, 'index'])->whereIn('kind', ['staff', 'payroll', 'leave-request', 'my-leave']);
Route::get('reports/human-resource/{kind}/export/{format}', [\App\Http\Controllers\HumanResourceReportController::class, 'export'])->whereIn('kind', ['staff','payroll','leave-request','my-leave'])->whereIn('format', ['pdf','xlsx'])->middleware('throttle:20,1,hr-report-export');
Route::get('reports/finance/{kind}', [\App\Http\Controllers\FinanceReportController::class, 'index'])->whereIn('kind', array_keys(\App\Http\Controllers\FinanceReportController::GRANTS));
Route::get('reports/finance/{kind}/export/{format}', [\App\Http\Controllers\FinanceReportController::class, 'export'])->whereIn('kind', array_keys(\App\Http\Controllers\FinanceReportController::GRANTS))->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,finance-report-export');
Route::get('reports/student-information/class-students', [\App\Http\Controllers\StudentInformationReportController::class, 'classStudents']);
Route::get('reports/student-information/{kind}', [\App\Http\Controllers\StudentInformationReportController::class, 'index'])->whereIn('kind', ['student-register', 'class-section', 'guardian', 'history', 'student-login', 'parent-login', 'class-subject', 'admission', 'sibling', 'student-profile', 'gender-ratio', 'teacher-ratio', 'online-admission']);
Route::get('reports/student-information/{kind}/export/{format}', [\App\Http\Controllers\StudentInformationReportController::class, 'export'])->whereIn('kind', ['student-register', 'class-section', 'guardian', 'history', 'student-login', 'parent-login', 'class-subject', 'admission', 'sibling', 'student-profile', 'gender-ratio', 'teacher-ratio', 'online-admission'])->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,student-report-export');
Route::get('reports/attendance/catalog', [\App\Http\Controllers\AttendanceReportController::class, 'catalog']);
Route::get('reports/attendance/{kind}', [\App\Http\Controllers\AttendanceReportController::class, 'index'])->whereIn('kind', array_keys(\App\Http\Controllers\AttendanceReportController::GRANTS));
Route::get('reports/attendance/{kind}/export/{format}', [\App\Http\Controllers\AttendanceReportController::class, 'export'])->whereIn('kind', array_keys(\App\Http\Controllers\AttendanceReportController::GRANTS))->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,attendance-report-export');
Route::get('reports/homework/{kind}', [\App\Http\Controllers\HomeworkReportController::class, 'index'])->whereIn('kind', array_keys(\App\Http\Controllers\HomeworkReportController::GRANTS));
Route::get('reports/homework/{kind}/detail', [\App\Http\Controllers\HomeworkReportController::class, 'detail'])->whereIn('kind', array_keys(\App\Http\Controllers\HomeworkReportController::GRANTS));
Route::get('reports/homework/{kind}/download', [\App\Http\Controllers\HomeworkReportController::class, 'download'])->whereIn('kind', array_keys(\App\Http\Controllers\HomeworkReportController::GRANTS));
Route::get('reports/homework/{kind}/export/{format}', [\App\Http\Controllers\HomeworkReportController::class, 'export'])->whereIn('kind', array_keys(\App\Http\Controllers\HomeworkReportController::GRANTS))->whereIn('format', ['pdf', 'xlsx'])->middleware('throttle:20,1,homework-report-export');
