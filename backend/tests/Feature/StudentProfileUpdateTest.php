<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudentProfileUpdateTest extends SchoolTestCase
{
    public function test_portal_profile_updates_are_scoped_and_use_school_fields(): void
    {
        Storage::fake('local');
        $settings = '/api/system-settings/student-profile-update';
        $profile = '/api/profile/student-fields';
        $this->admin();
        $this->getJson($settings)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['session_id' => 22, 'student_profile_edit' => 0, 'student_panel_login' => 1, 'parent_panel_login' => 1, 'student_photo' => 1, 'mobile_no' => 1, 'student_email' => 1, 'religion' => 1]);
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $base = ['session_id' => 22, 'class_section_id' => 1, 'guardian_name' => 'Guardian', 'guardian_phone' => '9000000000', 'guardian_email' => 'guardian@example.test', 'religion' => 'Original'];
        $first = $this->postJson('/api/students', ['firstname' => 'Alice', 'admission_no' => 'TEST-A', 'email' => 'alice@example.test'] + $base)->assertCreated()->json('id');
        $second = $this->postJson('/api/students', ['firstname' => 'Ben', 'admission_no' => 'TEST-B', 'email' => 'ben@example.test', 'sibling_id' => $first, 'sibling_verified' => true] + $base)->assertCreated()->json('id');
        $custom = DB::table('custom_fields')->insertGetId(['belong_to' => 'students', 'name' => 'Emergency note', 'type' => 'input', 'validation' => 0, 'weight' => 1]);
        $this->getJson($settings)->assertOk()->assertJsonCount(42, 'fields')->assertJsonPath('enabled', false);
        $this->getJson($profile)->assertForbidden();
        $toggle = fn ($code, $extra = []) => $this->patchJson($settings, ['enabled' => true, 'confirmed' => true, 'code' => $code] + $extra);
        $this->patchJson($settings, ['enabled' => true])->assertUnprocessable();
        $toggle('made_up')->assertUnprocessable();
        foreach (['firstname', 'mobile_no', 'student_email', 'student_photo', 'religion', 'guardian_name'] as $code) {
            $toggle($code)->assertOk();
        }
        $toggle('Emergency note', ['definition_id' => $custom])->assertOk();
        $this->patchJson($settings, ['enabled' => true, 'confirmed' => true])->assertOk();
        DB::table('permission_group')->whereIn('short_code', ['communicate', 'lesson_plan', 'academics', 'homework', 'human_resource', 'front_office', 'library'])->update(['is_active' => 1]);
        DB::table('permission_student')->whereIn('short_code', ['notice_board', 'syllabus_status', 'class_timetable', 'homework', 'visitor_book', 'library'])->update(['student' => 1, 'parent' => 1]);
        DB::table('sch_settings')->where('id', 1)->update(['timezone' => 'UTC']);
        $date = today()->toDateString();
        $firstEnrollment = DB::table('student_session')->where('student_id', $first)->value('id');
        $secondEnrollment = DB::table('student_session')->where('student_id', $second)->value('id');
        DB::table('subjects')->insert(['id' => 1, 'name' => 'Science', 'code' => 'SCI']);
        DB::table('subject_groups')->insert(['id' => 22, 'session_id' => 22, 'name' => 'Science group']);
        DB::table('subject_group_class_sections')->insert(['id' => 22, 'session_id' => 22, 'subject_group_id' => 22, 'class_section_id' => 1]);
        DB::table('subject_group_subjects')->insert(['id' => 22, 'session_id' => 22, 'subject_group_id' => 22, 'subject_id' => 1]);
        DB::table('lesson')->insert(['id' => 1, 'session_id' => 22, 'subject_group_subject_id' => 22, 'subject_group_class_sections_id' => 22, 'name' => 'Lesson']);
        DB::table('topic')->insert(['id' => 1, 'session_id' => 22, 'lesson_id' => 1, 'name' => 'Topic', 'status' => 1, 'complete_date' => $date]);
        $teacher = (array) DB::table('staff')->first();
        unset($teacher['id']);
        $teacher['employee_id'] = 'QA-TEACHER';
        $teacher['name'] = 'Teacher';
        $teacher['surname'] = 'Test';
        $teacherId = DB::table('staff')->insertGetId($teacher);
        DB::table('staff_roles')->insert(['staff_id' => $teacherId, 'role_id' => 2]);
        DB::table('class_teacher')->insert(['session_id' => 22, 'class_id' => 1, 'section_id' => 1, 'staff_id' => $teacherId]);
        DB::table('subject_timetable')->insert(['session_id' => 22, 'class_id' => 1, 'section_id' => 1, 'subject_group_id' => 22, 'subject_group_subject_id' => 22, 'staff_id' => $teacherId, 'day' => today()->format('l'), 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'time_from' => '09:00', 'time_to' => '10:00', 'room_no' => 'Lab']);
        DB::table('homework')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1, 'session_id' => 22, 'staff_id' => $teacherId, 'subject_group_subject_id' => 22, 'subject_id' => 1, 'homework_date' => $date, 'submit_date' => $date, 'description' => 'Homework']);
        DB::table('visitors_book')->insert(['name' => 'MY VISITOR', 'purpose' => 'Meeting', 'date' => $date, 'student_session_id' => $firstEnrollment]);
        DB::table('visitors_book')->insert(['name' => 'OTHER VISITOR', 'purpose' => 'Meeting', 'date' => $date, 'student_session_id' => $secondEnrollment]);
        DB::table('books')->insert(['id' => 1, 'book_title' => 'My book', 'book_no' => 'B1', 'author' => 'Author']);
        DB::table('books')->insert(['id' => 2, 'book_title' => 'Other book', 'book_no' => 'B2', 'author' => 'Author']);
        $member = DB::table('libarary_members')->insertGetId(['member_id' => $first, 'member_type' => 'student', 'library_card_no' => 'B-A']);
        $otherMember = DB::table('libarary_members')->insertGetId(['member_id' => $second, 'member_type' => 'student', 'library_card_no' => 'B-B']);
        DB::table('book_issues')->insert(['book_id' => 1, 'member_id' => $member, 'issue_date' => $date, 'duereturn_date' => $date, 'is_returned' => 0]);
        DB::table('book_issues')->insert(['book_id' => 2, 'member_id' => $otherMember, 'issue_date' => $date, 'duereturn_date' => $date, 'is_returned' => 0]);
        DB::table('student_attendences')->insert(['student_session_id' => $firstEnrollment, 'date' => $date, 'attendence_type_id' => 1]);
        $this->getJson($settings)->assertOk()->assertJsonCount(8, 'dashboard');
        $this->patchJson($settings, ['code' => 'notice_board', 'dashboard_portal' => 'student', 'enabled' => false, 'confirmed' => true])->assertOk();
        $this->patchJson($settings, ['code' => 'made_up', 'dashboard_portal' => 'parent', 'enabled' => false, 'confirmed' => true])->assertUnprocessable();
        $opts = ['session_id' => 22, 'password' => 'LocalTestPass123!', 'password_confirmation' => 'LocalTestPass123!', 'verified' => true];
        $studentLogin = $this->postJson('/api/students/'.$first.'/family/portal/student', ['email' => 'alice@example.test'] + $opts)->assertOk()->json('username');
        $parentLogin = $this->postJson('/api/students/'.$first.'/family/portal/parent', ['email' => 'guardian@example.test'] + $opts)->assertOk()->json('username');
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login($studentLogin, 'student', $opts['password'])->assertOk());
        $dashboard = $this->getJson('/api/dashboard/overview')->assertOk()
            ->assertJsonPath('portal_widgets.notice_board', false)->assertJsonPath('portal_widgets.welcome_student', true)
            ->assertJsonPath('portal_data.welcome_student.name', 'Alice')->assertJsonPath('portal_data.welcome_student.attendance', 100)
            ->assertJsonPath('portal_data.subject_progress.0.completed', 1)->assertJsonPath('portal_data.upcomming_class.0.subject', 'Science')
            ->assertJsonPath('portal_data.teacher_list.0.class_teacher', true)->assertJsonPath('portal_data.homework.0.status', 'Pending')
            ->assertJsonCount(1, 'portal_data.visitor_list')->assertJsonPath('portal_data.visitor_list.0.name', 'MY VISITOR')
            ->assertJsonCount(1, 'portal_data.library')->assertJsonPath('portal_data.library.0.book_title', 'My book');
        $this->patchJson($settings, ['code' => 'notice_board', 'dashboard_portal' => 'student', 'enabled' => true, 'confirmed' => true])->assertForbidden();
        $this->getJson($settings)->assertForbidden();
        $this->patchJson($settings, ['enabled' => false, 'confirmed' => true])->assertForbidden();
        $data = ['student_id' => $first, 'confirmed' => true];
        $this->getJson($profile)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('student_id', $first)->assertJsonCount(6, 'fields')->assertJsonCount(1, 'custom_fields');
        $this->postJson($profile, array_replace($data, ['student_id' => $second, 'firstname' => 'Denied']))->assertForbidden();
        $this->postJson($profile, $data + ['admission_no' => 'Denied'])->assertUnprocessable();
        $this->postJson($profile, $data + ['email' => 'not-recovery@example.test'])->assertUnprocessable();
        $this->postJson($profile, $data + ['guardian_name' => 'Wrong family'])->assertUnprocessable();
        $this->postJson($profile, $data + ['custom_fields' => ['students' => [9999 => 'Denied']]])->assertUnprocessable();
        $this->post($profile, $data + ['firstname' => 'Alice Updated', 'mobileno' => '9000000001', 'custom_fields' => ['students' => [$custom => 'Call home']], 'image' => UploadedFile::fake()->image('photo.png', 40, 40)], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('students', ['id' => $first, 'firstname' => 'Alice Updated', 'mobileno' => '9000000001']);
        Storage::disk('local')->assertExists(DB::table('students')->where('id', $first)->value('image'));
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $first, 'custom_field_id' => $custom, 'field_value' => 'Call home']);
        DB::table('sch_settings')->where('id', 1)->update(['religion' => 0]);
        $this->postJson($profile, $data + ['religion' => 'Blocked'])->assertUnprocessable();
        $this->assertDatabaseHas('students', ['id' => $first, 'religion' => 'Original']);
        DB::table('sch_settings')->where('id', 1)->update(['student_profile_edit' => 0]);
        $this->getJson($profile)->assertOk()->assertJsonPath('enabled', false);
        $this->postJson($profile, $data + ['firstname' => 'Denied'])->assertForbidden();
        DB::table('sch_settings')->where('id', 1)->update(['student_profile_edit' => 1]);
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login($parentLogin, 'parent', $opts['password'])->assertOk());
        $this->postJson('/api/profile/child', ['student_id' => $second])->assertOk();
        $this->getJson('/api/dashboard/overview')->assertOk()->assertJsonPath('portal_widgets.notice_board', true)
            ->assertJsonPath('portal_data.welcome_student.name', 'Ben')
            ->assertJsonCount(1, 'portal_data.visitor_list')->assertJsonPath('portal_data.visitor_list.0.name', 'OTHER VISITOR')
            ->assertJsonCount(1, 'portal_data.library')->assertJsonPath('portal_data.library.0.book_title', 'Other book');
        $this->getJson($profile)->assertOk()->assertJsonPath('student_id', $second);
        $this->postJson($profile, $data + ['firstname' => 'Wrong child'])->assertForbidden();
        $this->postJson($profile, ['student_id' => $second, 'confirmed' => true, 'firstname' => 'Ben Updated'])->assertOk();
        $this->assertDatabaseHas('students', ['id' => $second, 'firstname' => 'Ben Updated']);
        $this->assertDatabaseHas('students',['id' => $first, 'firstname' => 'Alice Updated']);
    }
}
