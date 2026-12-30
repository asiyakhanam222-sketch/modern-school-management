<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class StudentInformationReportTest extends SchoolTestCase
{
    private function path(string $kind, array $filters = []): string
    {
        return '/api/reports/student-information/'.$kind.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_student_report_screens_filters_and_permissions(): void
    {
        $this->getJson($this->path('student-register'))->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 51, 'class' => 'QA Class']);
        DB::table('sections')->insert(['id' => 51, 'section' => 'QA Section']);
        $pair = DB::table('class_sections')->insertGetId(['class_id' => 51, 'section_id' => 51]);
        DB::table('categories')->insert(['id' => 51, 'category' => 'QA Category']);
        $parent = DB::table('portal_users')->insertGetId(['role' => 'parent', 'username' => 'qa-parent', 'password' => 'never-export-this', 'is_active' => 'yes']);
        DB::table('students')->insert([
            ['id' => 51, 'parent_id' => $parent, 'firstname' => 'Lena', 'lastname' => 'QA', 'admission_no' => 'QA51', 'gender' => 'Female', 'admission_date' => '2026-01-10', 'is_active' => 'yes', 'category_id' => 51, 'rte' => 'yes', 'guardian_name' => 'QA Parent'],
            ['id' => 52, 'parent_id' => $parent, 'firstname' => 'Alex', 'lastname' => 'QA', 'admission_no' => 'QA52', 'gender' => 'Male', 'admission_date' => '2026-01-11', 'is_active' => 'yes', 'category_id' => 51, 'rte' => 'no', 'guardian_name' => 'QA Parent'],
        ]);
        DB::table('student_session')->insert([
            ['student_id' => 51, 'session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'is_leave' => 0, 'is_alumni' => 0],
            ['student_id' => 52, 'session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'is_leave' => 0, 'is_alumni' => 0],
        ]);
        DB::table('portal_users')->insert(['user_id' => 51, 'role' => 'student', 'username' => 'qa-student', 'password' => 'never-export-this', 'is_active' => 'yes']);
        $field = DB::table('custom_fields')->insertGetId(['name' => 'QA Field', 'belong_to' => 'students', 'type' => 'input', 'visible_on_table' => 1, 'is_active' => 1, 'weight' => 1]);
        DB::table('custom_field_values')->insert(['belong_table_id' => 51, 'custom_field_id' => $field, 'field_value' => 'QA Value']);
        DB::table('online_admissions')->insert(['class_section_id' => $pair, 'reference_no' => 'QA-APP', 'firstname' => 'Applicant', 'form_status' => 1, 'paid_status' => 1, 'is_enroll' => 0]);
        $application = DB::table('online_admissions')->value('id');
        DB::table('online_admission_payment')->insert(['online_admission_id' => $application, 'paid_amount' => 150, 'payment_mode' => 'Cash', 'date' => '2026-01-01']);
        $subject = DB::table('subjects')->insertGetId(['name' => 'QA Mathematics', 'code' => 'QA']);
        $group = DB::table('subject_groups')->insertGetId(['name' => 'QA Group', 'session_id' => 22]);
        $course = DB::table('subject_group_subjects')->insertGetId(['subject_group_id' => $group, 'subject_id' => $subject, 'session_id' => 22]);
        DB::table('subject_timetable')->insert(['session_id' => 22, 'class_id' => 51, 'section_id' => 51, 'subject_group_id' => $group, 'subject_group_subject_id' => $course, 'staff_id' => DB::table('staff')->value('id'), 'day' => 'Monday', 'time_from' => '09:00', 'time_to' => '10:00', 'start_time' => '09:00', 'end_time' => '10:00', 'room_no' => 'QA Room']);

        $data = $this->getJson($this->path('student-register'))->assertOk()->assertJsonPath('total', 0)->json();
        $class = collect($data['options']['class'])->firstWhere('name', 'QA Class')['ref'];
        $section = collect($data['options']['section'])->firstWhere('name', 'QA Section')['ref'];
        $category = collect($data['options']['category'])->firstWhere('name', 'QA Category')['ref'];
        $filters = compact('class', 'section');
        $this->getJson($this->path('student-register', $filters + ['category' => $category, 'rte' => 'yes']))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Custom: QA Field', 'QA Value');
        $this->getJson($this->path('student-register', ['class' => '51']))->assertNotFound();
        $this->getJson($this->path('class-section', $filters))->assertOk()->assertJsonPath('rows.0.Students', 2);
        $this->getJson($this->path('class-students', $filters))->assertOk()->assertJsonPath('total', 2);
        $this->getJson($this->path('guardian', $filters))->assertOk()->assertJsonPath('rows.0.Guardian name', 'QA Parent');
        $this->getJson($this->path('history', $filters + ['year' => 2026]))->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.Years', 1);
        foreach (['student-login', 'parent-login'] as $kind) {
            $result = $this->getJson($this->path($kind, $filters))->assertOk()->assertJsonPath('total', 2);
            $this->assertStringNotContainsString('never-export-this', $result->getContent());
            $this->assertStringNotContainsString('password', $result->getContent());
            $this->get($this->path($kind.'/export/xlsx', $filters))->assertOk();
        }
        $this->getJson($this->path('class-subject', $filters))->assertOk()->assertJsonPath('rows.0.Room number', 'QA Room');
        $this->getJson($this->path('admission', ['search_type' => 'period', 'from' => '2026-01-10', 'to' => '2026-01-10']))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->path('sibling', $filters))->assertOk()->assertJsonPath('rows.0.Siblings', 'Alex QA (QA Class QA Section)');
        $this->getJson($this->path('student-profile', $filters))->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.Custom: QA Field', 'QA Value');
        $this->getJson($this->path('gender-ratio', $filters))->assertOk()->assertJsonPath('rows.0.Boys / girls ratio', '1:1');
        $this->getJson($this->path('teacher-ratio', $filters))->assertOk()->assertJsonPath('rows.0.Student / teacher ratio', '2:1');
        $this->getJson($this->path('online-admission', $filters + ['admission_status' => '0']))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Payment status', 'Paid');
        $this->getJson($this->path('online-admission', $filters + ['admission_status' => '1']))->assertOk()->assertJsonPath('total', 0);
        $this->get($this->path('student-register/export/pdf', $filters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($this->path('guardian/export/xlsx', $filters))->assertOk();

        $this->getJson($this->path('student-login', $filters + ['q' => 'qa-student']))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->path('gender-ratio', $filters))->assertOk()->assertJsonPath('totals.Boys / girls ratio', '1:1');
        $this->getJson($this->path('teacher-ratio', $filters))->assertOk()->assertJsonPath('totals.Student / teacher ratio', '2:1');
        $this->getJson($this->path('admission', ['search_type' => 'period']))->assertOk()->assertJsonPath('total', 0);
        foreach (['class-section', 'history', 'class-subject', 'sibling', 'student-profile', 'gender-ratio', 'teacher-ratio', 'online-admission'] as $report) {
            $this->get($this->path($report.'/export/xlsx', $filters))->assertOk();
        }
        $this->get($this->path('admission/export/xlsx', ['search_type' => 'period', 'from' => '2026-01-10', 'to' => '2026-01-11']))->assertOk();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (['student-register', 'class-section', 'guardian', 'history', 'student-login', 'parent-login', 'class-subject', 'admission', 'sibling', 'student-profile', 'gender-ratio', 'teacher-ratio', 'online-admission'] as $kind) {
            $this->getJson($this->path($kind))->assertForbidden();
        }
        $this->getJson($this->path('class-students', $filters))->assertForbidden();
        $this->assertDatabaseCount('students', 2);
    }
}
