<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class StudentCustomFieldsTest extends SchoolTestCase
{
    private function setupSchool(): array
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        return ['session_id' => 22, 'firstname' => 'Sample', 'admission_no' => 'CUSTOM-1', 'class_section_id' => 1];
    }

    private function field(string $name, string $type, int $required = 0, string $options = '', string $belongs = 'students'): int
    {
        return DB::table('custom_fields')->insertGetId([
            'name' => $name, 'belong_to' => $belongs, 'type' => $type, 'bs_column' => 6,
            'validation' => $required, 'field_values' => $options, 'visible_on_table' => 1, 'weight' => 1, 'is_active' => 0,
        ]);
    }

    public function test_configured_fields_validate_real_values_and_permissions(): void
    {
        $profile = $this->setupSchool();
        $student = $this->postJson('/api/students', $profile)->assertCreated()->json('id');
        $text = $this->field('Preferred name', 'input', 1);
        $number = $this->field('Score', 'number');
        $select = $this->field('Learning group', 'select', 0, 'Blue, Green');
        $multiple = $this->field('Activities', 'multiselect', 0, 'Music, Sports');
        $checkbox = $this->field('Interests', 'checkbox', 0, 'Art, Sports');
        $textarea = $this->field('Notes', 'textarea');
        DB::table('custom_fields')->where('id', $textarea)->update(['visible_on_table' => 0]);
        $date = $this->field('Test date', 'date_picker');
        $datetime = $this->field('Appointment', 'date_picker_time');
        $color = $this->field('Preferred color', 'colorpicker');
        $link = $this->field('Portfolio', 'link');
        $foreign = $this->field('Staff-only field', 'input', 0, '', 'staff');

        $this->getJson('/api/student-information/custom-fields/options')->assertOk()->assertJsonCount(10, 'fields')
            ->assertJsonPath('fields.0.required', true)->assertJsonPath('fields.2.options.1', 'Green');
        $url = '/api/students/'.$student.'/custom-fields';
        $payload = ['session_id' => 22, 'custom_fields' => ['students' => [
            $text => 'Alex', $number => '2.5', $select => 'Green', $multiple => ['Music','Sports'],
            $checkbox => ['Art'], $textarea => "First line\nSecond line", $date => '2026-12-23',
            $datetime => '2026-12-23T13:45', $color => '#123abc', $link => 'https://example.test/',
        ]]];
        $this->patchJson($url, $payload)->assertOk()->assertJsonPath('fields.0.original_value', 'Alex')
            ->assertJsonPath('fields.3.original_value', 'Music,Sports');
        $this->getJson($url)->assertOk()->assertJsonPath('fields.6.value', '2026-12-23')->assertJsonPath('fields.7.value', '2026-12-23T13:45');
        $this->getJson('/api/students')->assertOk()->assertJsonCount(9, 'custom_fields.columns')
            ->assertJsonPath('custom_fields.values.'.$student.'.'.$text, 'Alex')
            ->assertJsonMissingPath('custom_fields.values.'.$student.'.'.$textarea);
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $student, 'custom_field_id' => $number, 'field_value' => '2.5']);
        foreach ([[$text=>''], [$number=>'abc'], [$select=>'Yellow'], [$multiple=>['Unknown']], [$date=>'2026-02-30'], [$link=>'javascript:alert(1)'], [$foreign=>'not allowed'], [99999=>'unknown']] as $invalid) {
            $this->patchJson($url, ['session_id' => 22, 'custom_fields' => ['students' => $invalid]])->assertUnprocessable();
        }
        $this->post($url, ['_method' => 'PATCH', 'session_id' => 22, 'custom_fields' => ['students' => [$multiple => ['', 'Sports']]]], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $student, 'custom_field_id' => $multiple, 'field_value' => 'Sports']);
        $this->patchJson($url, ['session_id' => 22, 'custom_fields' => ['students' => [$multiple => []]]])->assertOk();
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $student, 'custom_field_id' => $multiple, 'field_value' => '']);
        $this->getJson('/api/students/99999/custom-fields')->assertNotFound();

        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson($url)->assertForbidden();
        $this->patchJson($url, $payload)->assertForbidden();
        $this->getJson('/api/student-information/custom-fields/options')->assertForbidden();
    }

    public function test_admission_and_online_enrollment_keep_school_defined_data(): void
    {
        $profile = $this->setupSchool();
        $field = $this->field('Local program', 'select', 1, 'One, Two');
        $this->postJson('/api/students', $profile)->assertUnprocessable();
        $this->assertDatabaseMissing('students', ['admission_no' => 'CUSTOM-1']);
        $student = $this->postJson('/api/students', $profile + ['custom_fields' => ['students' => [$field => 'One']]])->assertCreated()->json('id');
        $this->getJson('/api/students/'.$student.'/custom-fields')->assertJsonPath('fields.0.value', 'One');
        $this->post('/api/students/'.$student, ['_method' => 'PATCH', 'session_id' => 22, 'firstname' => 'Edited',
            'admission_no' => 'CUSTOM-1', 'custom_fields' => ['students' => [$field => 'Two']]], ['Accept'=>'application/json'])->assertOk();
        $this->getJson('/api/students/'.$student.'/custom-fields')->assertJsonPath('fields.0.value', 'Two');

        $application = DB::table('online_admissions')->insertGetId(['reference_no' => 'CUSTOM-APP', 'firstname' => 'Applicant',
            'dob' => '2014-05-10', 'gender' => 'Other', 'class_section_id' => 1, 'is_enroll' => 0, 'form_status' => 1, 'paid_status' => 0]);
        $base = '/api/student-information/online-admissions/'.$application;
        $this->getJson($base.'/custom-fields')->assertOk()->assertJsonPath('fields.0.value', '');
        $enroll = ['session_id' => 22, 'admission_no' => 'CUSTOM-APP-NEW', 'class_section_id' => 1];
        $this->postJson($base.'/enroll', $enroll)->assertUnprocessable();
        $this->assertDatabaseMissing('students', ['admission_no' => 'CUSTOM-APP-NEW']);
        $this->patchJson($base.'/custom-fields', ['custom_fields' => ['students' => [$field => 'One']]])->assertOk()->assertJsonPath('fields.0.value', 'One');
        $this->patchJson($base, ['firstname' => 'Applicant', 'class_section_id' => 1, 'custom_fields' => ['students' => [$field => 'Two']]])->assertOk();
        DB::table('custom_fields')->where('id', $field)->update(['field_values' => 'One, Three']);
        $second = $this->postJson($base.'/enroll', $enroll)->assertCreated()->json('id');
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $second, 'custom_field_id' => $field, 'field_value' => 'Two']);
        $this->assertDatabaseHas('online_admission_custom_field_value', ['belong_table_id' => $application, 'custom_field_id' => $field, 'field_value' => 'Two']);
        $this->getJson('/api/students/'.$second.'/custom-fields')->assertJsonPath('fields.0.value', 'Two');
        $this->patchJson($base.'/custom-fields', ['custom_fields' => ['students' => [$field => 'One']]])->assertConflict();
    }
}
