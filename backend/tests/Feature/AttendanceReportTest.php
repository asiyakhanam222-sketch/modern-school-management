<?php

namespace Tests\Feature;

use App\Http\Controllers\AttendanceReportController;
use Database\Seeders\AttendanceTypeSeeder;
use Illuminate\Support\Facades\DB;

class AttendanceReportTest extends SchoolTestCase
{
    private function path(string $kind, array $filters = []): string
    {
        return '/api/reports/attendance/'.$kind.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_legacy_attendance_reports_and_setting_modes(): void
    {
        $this->getJson($this->path('catalog'))->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('academic_sessions')->where('id', 22)->update(['session' => '2026-27']);
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['session_id' => 22, 'attendence_type' => 0, 'biometric' => 1, 'start_month' => 4]);
        $this->seed(AttendanceTypeSeeder::class);
        DB::table('staff_attendance_type')->insert(['id' => 1, 'type' => 'Present', 'key_value' => 'P', 'long_lang_name' => 'present', 'is_active' => 'yes']);
        DB::table('classes')->insert(['id' => 51, 'class' => 'QA Class']);
        DB::table('sections')->insert(['id' => 51, 'section' => 'QA Section']);
        DB::table('class_sections')->insert(['class_id' => 51, 'section_id' => 51]);
        DB::table('students')->insert([
            ['id' => 51, 'firstname' => 'Lena', 'admission_no' => 'QA51', 'gender' => 'Female', 'is_active' => 'yes'],
            ['id' => 52, 'firstname' => 'Alex', 'admission_no' => 'QA52', 'gender' => 'Male', 'is_active' => 'yes'],
        ]);
        $one = DB::table('student_session')->insertGetId(['student_id' => 51, 'session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'is_leave' => 0, 'is_alumni' => 0]);
        $two = DB::table('student_session')->insertGetId(['student_id' => 52, 'session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'is_leave' => 0, 'is_alumni' => 0]);
        DB::table('student_attendences')->insert([
            ['student_session_id' => $one, 'date' => '2026-12-07', 'attendence_type_id' => 1, 'biometric_attendence' => 1, 'qrcode_attendance' => 0, 'biometric_device_data' => '{"serial_number":"QA123","ip":"192.0.2.1"}', 'user_agent' => 'QA', 'is_active' => 'yes', 'created_at' => '2026-12-07 09:00:00'],
            ['student_session_id' => $two, 'date' => '2026-12-07', 'attendence_type_id' => 4, 'biometric_attendence' => 0, 'qrcode_attendance' => 0, 'biometric_device_data' => null, 'user_agent' => null, 'is_active' => 'yes', 'created_at' => '2026-12-07 09:00:00'],
            ['student_session_id' => $one, 'date' => '2026-12-08', 'attendence_type_id' => 5, 'biometric_attendence' => 0, 'qrcode_attendance' => 0, 'biometric_device_data' => null, 'user_agent' => null, 'is_active' => 'yes', 'created_at' => '2026-12-08 09:00:00'],
        ]);
        DB::table('staff_attendance')->insert(['staff_id' => DB::table('staff')->value('id'), 'staff_attendance_type_id' => 1, 'date' => '2026-12-07', 'biometric_attendence' => 0, 'qrcode_attendance' => 0, 'remark' => '', 'is_active' => 1]);
        $this->getJson($this->path('catalog'))->assertOk()->assertJsonCount(7, 'enabled')->assertJsonMissing(['period-monthly']);
        $data = $this->getJson($this->path('student-monthly'))->assertOk()->assertJsonPath('total', 0)->json();
        $class = collect($data['options']['class'])->firstWhere('name', 'QA Class')['ref'];
        $section = collect($data['options']['section'])->firstWhere('name', 'QA Section')['ref'];
        $pair = compact('class', 'section');
        $month = $pair + ['month' => 12, 'year' => 2026];
        $this->getJson($this->path('student-monthly', $month))->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.Gross present %', 100)->assertJsonPath('rows.0.07', 'Present')->assertJsonPath('rows.0.08', 'Holiday')->assertJsonPath('rows.1.Gross present %', 0);
        $this->getJson($this->path('daily-attendance', ['date' => '2026-12-07']))->assertOk()->assertJsonPath('rows.0.Total present', 1)->assertJsonPath('rows.0.Total absent', 1)->assertJsonPath('rows.0.Female present', 1)->assertJsonPath('rows.0.Male absent', 1)->assertJsonPath('rows.0.Present %', 50);
        $this->getJson($this->path('student-daywise', $pair + ['date' => '2026-12-07', 'source' => 'biometric']))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.IP address', '192.0.2.1');
        $this->getJson($this->path('staff-daywise', ['date' => '2026-12-07']))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Attendance', 'Present');
        $this->getJson($this->path('staff-monthly', ['month' => 12, 'year' => 2026]))->assertOk()->assertJsonPath('rows.0.Gross present %', 100);
        $types = $this->getJson($this->path('student-type'))->assertOk()->json('options.attendance_type');
        $type = collect($types)->firstWhere('name', 'Present')['ref'];
        $typeFilters = $pair + ['attendance_type' => $type, 'search_type' => 'period', 'from' => '2026-12-07', 'to' => '2026-12-07'];
        $this->getJson($this->path('student-type', $typeFilters))->assertOk()->assertJsonPath('rows.0.Count', 1);
        $this->getJson($this->path('biometric-log'))->assertOk()->assertJsonPath('rows.0.Device serial number', 'QA123');
        foreach (['student-monthly' => $month, 'student-type' => $typeFilters, 'daily-attendance' => ['date' => '2026-12-07'], 'student-daywise' => $pair + ['date' => '2026-12-07'], 'staff-daywise' => ['date' => '2026-12-07'], 'staff-monthly' => ['month' => 12, 'year' => 2026], 'biometric-log' => []] as $kind => $filter) {
            $this->get($this->path($kind.'/export/xlsx', $filter))->assertOk();
        }
        $this->get($this->path('daily-attendance/export/pdf', ['date' => '2026-12-07']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson($this->path('student-monthly', ['class' => '51']))->assertNotFound();
        $this->getJson($this->path('period-monthly'))->assertNotFound();

        DB::table('sch_settings')->update(['attendence_type' => 1, 'biometric' => 0]);
        $subject = DB::table('subjects')->insertGetId(['name' => 'Mathematics', 'code' => 'QA']);
        $group = DB::table('subject_groups')->insertGetId(['name' => 'QA Group', 'session_id' => 22]);
        $course = DB::table('subject_group_subjects')->insertGetId(['subject_group_id' => $group, 'subject_id' => $subject, 'session_id' => 22]);
        $period = DB::table('subject_timetable')->insertGetId(['session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'subject_group_id' => $group, 'subject_group_subject_id' => $course, 'staff_id' => DB::table('staff')->value('id'), 'day' => 'Monday', 'time_from' => '09:00', 'time_to' => '10:00', 'start_time' => '09:00', 'end_time' => '10:00']);
        DB::table('student_subject_attendances')->insert(['student_session_id' => $one, 'subject_timetable_id' => $period, 'attendence_type_id' => 1, 'date' => '2026-12-07']);
        $this->getJson($this->path('catalog'))->assertOk()->assertJsonCount(4, 'enabled');
        $this->getJson($this->path('student-monthly'))->assertNotFound();
        $this->getJson($this->path('biometric-log'))->assertNotFound();
        $data = $this->getJson($this->path('student-period'))->assertOk()->json('options');
        $student = collect($data['student'])->firstWhere('name', 'Lena (QA51)')['ref'];
        $subject = $data['subject'][0]['ref'];
        $periodFilters = $pair + ['month' => 12, 'subject' => $subject];
        $this->getJson($this->path('period-monthly', $periodFilters))->assertOk()->assertJsonPath('rows.0.07', 'Mathematics 09:00–10:00: Present')->assertJsonPath('rows.1.07', 'Mathematics 09:00–10:00: Not marked');
        $this->getJson($this->path('student-period', $periodFilters + ['student' => $student]))->assertOk()->assertJsonPath('total', 31)->assertJsonPath('rows.6.Period attendance', 'Mathematics 09:00–10:00: Present');
        $this->get($this->path('period-monthly/export/xlsx', $periodFilters))->assertOk();
        $this->get($this->path('student-period/export/xlsx', $periodFilters + ['student' => $student]))->assertOk();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        $this->getJson($this->path('catalog'))->assertForbidden();
        foreach (array_keys(AttendanceReportController::GRANTS) as $kind) {
            $this->getJson($this->path($kind))->assertForbidden();
        }
        $this->assertDatabaseCount('student_attendences', 3);
        $this->assertDatabaseCount('staff_attendance', 1);
        $this->assertDatabaseCount('student_subject_attendances', 1);
    }
}
