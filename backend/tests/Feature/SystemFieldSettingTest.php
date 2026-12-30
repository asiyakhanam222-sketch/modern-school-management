<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class SystemFieldSettingTest extends SchoolTestCase
{
    public function test_hidden_fields_are_enforced_without_erasing_existing_records(): void
    {
        $endpoint = '/api/system-settings/system-fields';
        $this->admin();
        $this->getJson($endpoint)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['session_id' => 22]);
        $this->getJson($endpoint)->assertOk()->assertJsonCount(44, 'groups.student')->assertJsonCount(25, 'groups.staff');
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        DB::table('student_edit_fields')->insert(['name' => 'roll_no', 'status' => 1]);
        DB::table('online_admission_fields')->insert(['name' => 'roll_no', 'status' => 1]);
        $student = ['session_id' => 22, 'class_section_id' => 1, 'admission_no' => 'FIELD-SETTING', 'firstname' => 'QA', 'roll_no' => 'ORIGINAL'];
        $id = $this->postJson('/api/students', $student)->assertCreated()->json('id');
        $change = fn ($code, $enabled) => $this->patchJson($endpoint, ['code' => $code, 'enabled' => $enabled, 'confirmed' => true]);
        $this->patchJson($endpoint, ['code' => 'roll_no', 'enabled' => false])->assertUnprocessable();
        $change('student_barcode', false)->assertUnprocessable();
        $change('route_list', false)->assertOk();
        $change('hostel_id', false)->assertOk();
        $newStudent = $this->postJson('/api/students', array_replace($student, [
            'admission_no' => 'HIDDEN-CAMPUS',
            'campus' => ['enabled' => true, 'vehicle_route_id' => 1000, 'pickup_id' => 1000, 'hostel_room_id' => 1000, 'month_ids' => [1000]],
        ]))->assertCreated()->json('id');
        $this->assertDatabaseHas('student_session', ['student_id' => $newStudent, 'vehroute_id' => null, 'route_pickup_point_id' => null, 'hostel_room_id' => null]);
        $change('hostel_id', true)->assertOk();
        $change('route_list', true)->assertOk();
        $change('roll_no', false)->assertOk();
        $this->assertDatabaseHas('student_edit_fields', ['name' => 'roll_no', 'status' => 0]);
        $this->assertDatabaseHas('online_admission_fields', ['name' => 'roll_no', 'status' => 0]);
        $this->getJson('/api/students/options')->assertJsonFragment(['hidden_fields' => ['roll_no']]);
        $this->patchJson('/api/students/'.$id, array_replace($student, ['roll_no' => 'BLOCKED', 'firstname' => 'Updated']))->assertOk();
        $this->assertDatabaseHas('students', ['id' => $id, 'roll_no' => 'ORIGINAL', 'firstname' => 'Updated']);
        $change('roll_no', true)->assertOk();
        $this->patchJson('/api/students/'.$id, array_replace($student, ['roll_no' => 'ALLOWED']))->assertOk();
        $this->assertDatabaseHas('students', ['id' => $id, 'roll_no' => 'ALLOWED']);

        $hr = '/api/hr/workspace/';
        $department = $this->postJson($hr.'departments', ['department_name' => 'Science', 'confirmed' => true])->assertOk()->json('ref');
        $designation = $this->postJson($hr.'designations', ['designation' => 'Teacher', 'confirmed' => true])->assertOk()->json('ref');
        $staff = ['employee_id' => 'FIELD-HR', 'name' => 'QA', 'surname' => 'Staff', 'email' => 'field@example.test', 'contact_no' => '9000000000', 'gender' => 'Female', 'dob' => '1990-01-01', 'date_of_joining' => '2020-01-01', 'department' => $department, 'designation' => $designation, 'qualification' => 'Original', 'confirmed' => true];
        $ref = $this->postJson($hr.'staff', $staff)->assertOk()->json('ref');
        $change('staff_qualification', false)->assertOk();
        $change('staff_last_name', false)->assertOk();
        $change('staff_designation', false)->assertOk();
        $this->getJson($hr.'staff?q=FIELD-HR')->assertOk()->assertJsonMissingPath('fields.qualification');
        $this->patchJson($hr.'staff?ref='.$ref, array_replace($staff, ['qualification' => 'Blocked']))->assertOk();
        $this->assertDatabaseHas('staff', ['employee_id' => 'FIELD-HR', 'qualification' => 'Original', 'surname' => 'Staff']);
        $this->getJson($hr.'staff?q=FIELD-HR')->assertJsonMissingPath('fields.surname')->assertJsonMissingPath('fields.designation');
        $change('staff_last_name', true)->assertOk();
        $change('staff_designation', true)->assertOk();
        $change('staff_qualification', true)->assertOk();
        $this->patchJson($hr.'staff?ref='.$ref, array_replace($staff, ['qualification' => 'Allowed']))->assertOk();
        $this->assertDatabaseHas('staff', ['employee_id' => 'FIELD-HR', 'qualification' => 'Allowed']);
        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson($endpoint)->assertForbidden();
        $change('roll_no', false)->assertForbidden();
    }
}
