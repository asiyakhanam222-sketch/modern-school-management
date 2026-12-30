<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

class StudentInformationTest extends SchoolTestCase
{
    public function test_full_profile_fields_and_private_document_upload(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $fields = ['session_id' => 22, 'firstname' => 'Sample', 'admission_no' => 'FIELD-1', 'class_section_id' => 1,
            'roll_no' => 'ROLL-42', 'adhar_no' => '000000000001', 'samagra_id' => 'LOCAL-TEST', 'bank_account_no' => '000123456789',
            'bank_name' => 'Sample Bank', 'ifsc_code' => 'TESTCODE', 'guardian_phone' => '9000000000'];
        foreach (['mobileno', 'father_phone', 'mother_phone', 'guardian_phone'] as $phoneField) {
            foreach (['123456789', '12345678901', '123456789a'] as $invalidPhone) {
                $this->postJson('/api/students', array_replace($fields, [$phoneField => $invalidPhone]))
                    ->assertUnprocessable()->assertJsonValidationErrors($phoneField);
            }
        }
        $this->postJson('/api/students', array_replace($fields, ['firstname' => '1234']))
            ->assertUnprocessable()->assertJsonValidationErrors('firstname');
        foreach ([
            ['adhar_no', '00000000001'],
            ['adhar_no', '00000000000A'],
            ['pincode', '12345'],
            ['pincode', '12345A'],
            ['gender', 'invalid'],
            ['blood_group', 'invalid'],
            ['rte', 'invalid'],
            ['guardian_is', 'invalid'],
            ['religion', 'Rel123'],
            ['cast', '123'],
            ['state', '12'],
            ['city', 'City123'],
            ['guardian_relation', '123'],
            ['bank_account_no', 'ABC123'],
            ['height', 'five'],
            ['weight', '2kg'],
        ] as [$field, $value]) {
            $this->postJson('/api/students', array_replace($fields, [$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->postJson('/api/students', $fields + ['dob' => '2015-01-01', 'admission_date' => '2014-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('admission_date');
        $this->postJson('/api/students', $fields + ['dob' => '2015-01-01', 'measurement_date' => '2014-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('measurement_date');
        $this->postJson('/api/students', $fields + ['measurement_date' => today()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('measurement_date');
        $fields['mobileno'] = '0123456789';
        $student = $this->post('/api/students', $fields + [
            'image' => UploadedFile::fake()->create('photo.png', 10, 'image/png'),
            'documents' => [['title' => 'Test document', 'file' => UploadedFile::fake()->create('sample.pdf', 10, 'application/pdf')]],
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $detail = $this->getJson('/api/students/'.$student)->assertOk()->assertJsonPath('adhar_no', '000000000001')
            ->assertJsonPath('bank_name', 'Sample Bank')->assertJsonPath('photos.image', true)->assertJsonPath('documents.0.title', 'Test document');
        $this->postJson('/api/students', $fields)->assertUnprocessable()->assertJsonValidationErrors('admission_no');
        DB::table('students')->where('id', $student)->update(['adhar_no' => 'LEGACY-ID']);
        $update = ['session_id' => 22, 'firstname' => 'Sample', 'admission_no' => 'FIELD-1'];
        $this->patchJson('/api/students/'.$student, $update + ['adhar_no' => 'LEGACY-ID'])->assertOk();
        $this->patchJson('/api/students/'.$student, $update + ['adhar_no' => 'INVALID-ID'])
            ->assertUnprocessable()->assertJsonValidationErrors('adhar_no');
        $this->assertDatabaseHas('students', ['id' => $student, 'adhar_no' => 'LEGACY-ID']);
        DB::table('filetypes')->insert([
            'file_extension' => 'pdf', 'file_mime' => 'application/pdf', 'file_size' => 10240,
            'image_extension' => 'jpeg', 'image_mime' => 'image/jpeg', 'image_size' => 10240,
        ]);
        $this->post('/api/students', ['admission_no' => 'BAD-IMAGE'] + $fields + [
            'image' => UploadedFile::fake()->image('disallowed.png'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->post('/api/students', ['admission_no' => 'BAD-DOC'] + $fields + [
            'documents' => [['title' => 'Too large', 'file' => UploadedFile::fake()->create('large.pdf', 20, 'application/pdf')]],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('documents.0.file');
        $this->assertDatabaseMissing('students', ['admission_no' => 'BAD-IMAGE']);
        $this->assertDatabaseMissing('students', ['admission_no' => 'BAD-DOC']);
        $doc = $detail->json('documents.0.id');
        $this->get('/api/students/'.$student.'/attachments/documents/'.$doc)->assertOk();
        $this->get('/api/students/'.$student.'/attachments/image')->assertOk();
        $this->get('/api/students/'.$student.'/attachments/unknown')->assertNotFound();
        $this->getJson('/api/students?search=ROLL-42')->assertJsonPath('records.total', 1)->assertJsonMissingPath('records.data.0.adhar_no');
        $this->patchJson('/api/students/'.$student, ['session_id' => 22, 'firstname' => 'Updated', 'admission_no' => 'FIELD-1', 'ifsc_code' => 'UPDATED'])->assertOk();
        $this->getJson('/api/students/'.$student)->assertJsonPath('ifsc_code', 'UPDATED')->assertJsonPath('photos.image', true);
        $this->post('/api/students', ['admission_no' => 'INVALID'] + $fields + [
            'documents' => [['title' => 'Missing file']],
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseMissing('students', ['admission_no' => 'INVALID']);
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson('/api/students/'.$student)->assertForbidden();
        $this->get('/api/students/'.$student.'/attachments/documents/'.$doc)->assertForbidden();
    }
    public function test_student_master_records_lifecycle_and_online_admission(): void
    {
        $base = '/api/student-information/';
        $this->getJson($base.'categories')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();

        $category = $this->postJson($base.'categories', ['category' => 'General'])->assertCreated()->json('id');
        $house = $this->postJson($base.'houses', ['house_name' => 'Ruby'])->assertCreated()->json('id');
        $reason = $this->postJson($base.'disable-reasons', ['reason' => 'Transferred'])->assertCreated()->json('id');
        $this->patchJson($base.'houses/'.$house, ['house_name' => 'Ruby House', 'description' => 'Sample house'])->assertOk();
        $this->getJson($base.'houses')->assertJsonPath('rows.0.house_name', 'Ruby House');
        $this->postJson($base.'categories', ['category' => 'General'])->assertUnprocessable();

        DB::table('classes')->insert([['id' => 1, 'class' => 'Five'], ['id' => 2, 'class' => 'Six']]);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert([['id' => 1, 'class_id' => 1, 'section_id' => 1], ['id' => 2, 'class_id' => 2, 'section_id' => 1]]);
        $fields = ['session_id' => 22, 'firstname' => 'Sample student', 'admission_no' => 'STU-1',
            'class_section_id' => 1, 'category_id' => $category, 'school_house_id' => $house, 'middlename' => 'A'];
        $student = $this->postJson('/api/students', $fields)->assertCreated()->json('id');
        $this->getJson('/api/students/options')->assertJsonPath('categories.'.$category, 'General');
        $this->getJson('/api/students')->assertJsonPath('records.data.0.middlename', 'A');
        $this->deleteJson($base.'categories/'.$category)->assertUnprocessable();
        $this->deleteJson($base.'houses/'.$house)->assertUnprocessable();

        $this->getJson($base.'disabled?state=active')->assertJsonPath('total', 1);
        $this->patchJson($base.'disabled/'.$student, ['session_id' => 22, 'active' => false])->assertUnprocessable();
        $this->patchJson($base.'disabled/'.$student, ['session_id' => 22, 'active' => false, 'reason_id' => $reason,
            'date' => today()->toDateString(), 'note' => 'Transferred to another school'])->assertOk();
        $this->getJson($base.'disabled')->assertJsonPath('rows.0.reason', 'Transferred')->assertJsonPath('total', 1);
        $this->getJson('/api/students')->assertJsonPath('records.total', 0);
        $this->deleteJson($base.'disable-reasons/'.$reason)->assertUnprocessable();
        $this->patchJson($base.'disabled/'.$student, ['session_id' => 22, 'active' => true])->assertOk();
        $this->getJson('/api/students')->assertJsonPath('records.total', 1);

        $this->patchJson($base.'multi-class/'.$student, ['session_id' => 22, 'pair_ids' => [1, 1]])->assertUnprocessable();
        $this->patchJson($base.'multi-class/'.$student, ['session_id' => 22, 'pair_ids' => [1, 2]])->assertOk();
        $this->getJson($base.'multi-class')->assertJsonCount(2, 'rows.0.enrollments');
        $this->deleteJson('/api/students/'.$student, ['session_id' => 22])->assertUnprocessable();
        $this->patchJson($base.'multi-class/'.$student, ['session_id' => 22, 'pair_ids' => [1]])->assertOk();
        $this->assertDatabaseCount('student_session', 2);
        $this->assertDatabaseHas('student_session', ['student_id' => $student, 'class_id' => 2, 'is_leave' => 1]);
        $this->patchJson($base.'multi-class/'.$student, ['session_id' => 22, 'pair_ids' => [1, 2]])->assertOk();
        $this->assertDatabaseCount('student_session', 2);
        $secondary = DB::table('student_session')->where('student_id', $student)->where('class_id', 2)->value('id');
        $this->deleteJson('/api/students/'.$student, ['session_id' => 22, 'enrollment_id' => $secondary])->assertOk();
        $this->assertDatabaseHas('student_session', ['id' => $secondary, 'is_leave' => 1]);
        $this->assertDatabaseHas('student_session', ['student_id' => $student, 'class_id' => 1, 'is_leave' => 0]);

        $unused = $this->postJson('/api/students', ['admission_no' => 'STU-2', 'firstname' => 'Unused'] + $fields)->assertCreated()->json('id');
        $this->postJson($base.'bulk-delete', ['session_id' => 22, 'student_ids' => [$unused, $student], 'confirmation' => 'DELETE'])->assertUnprocessable();
        $this->assertDatabaseHas('students', ['id' => $unused]);
        $this->postJson($base.'bulk-delete', ['session_id' => 22, 'student_ids' => [$unused], 'confirmation' => 'NO'])->assertUnprocessable();
        $this->postJson($base.'bulk-delete', ['session_id' => 22, 'student_ids' => [$unused], 'confirmation' => 'DELETE'])->assertOk()->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('students', ['id' => $unused]);
        $this->assertDatabaseHas('students', ['id' => $student]);

        $protected = $this->postJson('/api/students', ['admission_no' => 'STU-4', 'firstname' => 'With attendance'] + $fields)->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id', $protected)->value('id');
        DB::table('student_attendences')->insert(['student_session_id' => $enrollment]);
        $this->postJson($base.'bulk-delete', ['session_id' => 22, 'student_ids' => [$protected], 'confirmation' => 'DELETE'])->assertUnprocessable();
        $this->assertDatabaseHas('students', ['id' => $protected]);
        $this->assertDatabaseHas('student_attendences', ['student_session_id' => $enrollment]);

        Storage::fake('local');
        $application = DB::table('online_admissions')->insertGetId(['reference_no' => 'APP1', 'firstname' => 'Applicant', 'lastname' => 'Test',
            'dob' => '2014-05-10', 'gender' => 'Female', 'class_section_id' => 1, 'is_enroll' => 0, 'form_status' => 0, 'paid_status' => 0]);
        $url = $base.'online-admissions';
        $this->getJson($url.'?status=draft')->assertJsonPath('total', 1);
        $this->getJson($url.'/'.$application)->assertJsonPath('reference_no', 'APP1');
        $this->patchJson($url.'/'.$application, ['firstname' => 'Applicant revised', 'class_section_id' => 1, 'bank_name' => 'Sample Bank', 'blood_group' => 'A+', 'father_occupation' => 'Teacher', 'samagra_id' => 'APP-LOCAL'])->assertOk();
        $this->post($url.'/'.$application, ['_method' => 'PATCH', 'firstname' => 'Applicant revised',
            'image' => UploadedFile::fake()->create('app.png', 10, 'image/png'),
            'document' => UploadedFile::fake()->create('application.pdf', 10, 'application/pdf')],
            ['Accept' => 'application/json'])->assertOk();
        $this->getJson($url.'/'.$application)->assertJsonPath('attachments.image', true)->assertJsonPath('attachments.document', true);
        $this->get($url.'/'.$application.'/attachments/document')->assertOk();
        $enroll = ['session_id' => 22, 'admission_no' => 'STU-3', 'class_section_id' => 1];
        $this->postJson($url.'/'.$application.'/enroll', $enroll)->assertUnprocessable();
        DB::table('online_admissions')->where('id', $application)->update(['form_status' => 1]);
        $student2 = $this->postJson($url.'/'.$application.'/enroll', $enroll)->assertCreated()->json('id');
        $this->assertDatabaseHas('students', ['id' => $student2, 'admission_no' => 'STU-3', 'firstname' => 'Applicant revised', 'bank_name' => 'Sample Bank', 'blood_group' => 'A+', 'father_occupation' => 'Teacher', 'samagra_id' => 'APP-LOCAL']);
        $this->assertDatabaseHas('online_admissions', ['id' => $application, 'is_enroll' => 1]);
        $this->getJson('/api/students/'.$student2)->assertJsonPath('photos.image', true)->assertJsonPath('documents.0.title', 'Online admission document');
        $this->get('/api/students/'.$student2.'/attachments/image')->assertOk();
        $this->get($url.'/'.$application.'/attachments/document')->assertOk();
        $this->postJson($url.'/'.$application.'/enroll', $enroll)->assertUnprocessable();
        $this->deleteJson($url.'/'.$application)->assertUnprocessable();

        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson($base.'disabled')->assertForbidden();
        $this->getJson($base.'multi-class')->assertForbidden();
        $this->getJson($base.'online-admissions')->assertForbidden();
    }
}
