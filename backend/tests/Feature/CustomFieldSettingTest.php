<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class CustomFieldSettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/custom-fields';

    private function payload(array $changes = []): array
    {
        return array_replace([
            'group' => 'students', 'type' => 'select', 'column' => 6,
            'name' => 'QA Choice', 'values' => 'Red,Blue',
            'required' => false, 'visible' => true, 'confirmed' => true,
        ], $changes);
    }

    public function test_configuration_reaches_student_and_staff_workflows_and_preserves_values(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'QA Class']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $this->postJson(self::PATH, $this->payload(['values' => '']))->assertUnprocessable();
        $this->postJson(self::PATH, $this->payload(['confirmed' => false]))->assertUnprocessable();
        $this->postJson(self::PATH, $this->payload())->assertOk();
        $this->postJson(self::PATH, $this->payload())->assertUnprocessable();
        $this->postJson(self::PATH, $this->payload(['name' => 'QA Text', 'type' => 'input', 'values' => '']))->assertOk();
        $fields = $this->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'fields')->json('fields');
        $first = $fields[0]['ref'];
        $second = $fields[1]['ref'];
        $this->patchJson(self::PATH.'/order', ['group' => 'students', 'order' => [$second, $first], 'confirmed' => true])->assertOk();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('fields.0.ref', $second);
        $id = DB::table('custom_fields')->where('name', 'QA Choice')->value('id');
        $this->getJson('/api/student-information/custom-fields/options')->assertOk()->assertJsonPath('fields.1.options.1', 'Blue');
        $student = $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'QA', 'admission_no' => 'QA-CF', 'class_section_id' => 1, 'custom_fields' => ['students' => [$id => 'Blue']]])->assertCreated()->json('id');
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $student, 'custom_field_id' => $id, 'field_value' => 'Blue']);
        $this->patchJson(self::PATH, $this->payload(['ref' => $first, 'values' => 'Red']))->assertUnprocessable();
        $this->patchJson(self::PATH, $this->payload(['ref' => $first, 'group' => 'staff']))->assertUnprocessable();
        $this->deleteJson(self::PATH, ['ref' => $first, 'confirmed' => true])->assertUnprocessable();
        $this->patchJson(self::PATH, $this->payload(['ref' => $first, 'values' => 'Red,Blue,Gold']))->assertOk();
        $this->deleteJson(self::PATH, ['ref' => $second, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $student, 'custom_field_id' => $id, 'field_value' => 'Blue']);

        $this->postJson(self::PATH, $this->payload(['group' => 'staff', 'name' => 'QA Staff Options', 'type' => 'checkbox', 'values' => 'Art,Music', 'required' => true]))->assertOk();
        $this->postJson(self::PATH, $this->payload(['group' => 'transfer_certificate', 'name' => 'QA TC', 'type' => 'input', 'values' => '']))->assertOk();
        $hr = '/api/hr/workspace/';
        $staffInfo = $this->getJson($hr.'staff')->assertOk()->assertJsonPath('custom_fields.0.name', 'QA Staff Options')->json();
        $staffField = $staffInfo['custom_fields'][0]['ref'];
        $staffFieldId = DB::table('custom_fields')->where('name', 'QA Staff Options')->value('id');
        $department = $this->postJson($hr.'departments', ['department_name' => 'QA Department', 'confirmed' => true])->assertOk()->json('ref');
        $designation = $this->postJson($hr.'designations', ['designation' => 'QA Designation', 'confirmed' => true])->assertOk()->json('ref');
        $staff = [
            'employee_id' => 'QA-CF-STAFF', 'name' => 'QA', 'surname' => 'Staff',
            'email' => 'cf-staff@example.test', 'contact_no' => '9000000000', 'gender' => 'Female',
            'dob' => '1990-01-01', 'date_of_joining' => '2020-01-01',
            'department' => $department, 'designation' => $designation,
            'role_ref' => array_search('Teacher', $staffInfo['roles'], true), 'confirmed' => true,
        ];
        $this->postJson($hr.'staff', $staff + ['custom' => [$staffField => ['Bad']]])->assertUnprocessable();
        $staffRef = $this->post($hr.'staff', $staff + ['custom' => [$staffField => ['', 'Art', 'Music']]], ['Accept' => 'application/json'])->assertOk()->json('ref');
        $staffId = DB::table('staff')->where('employee_id', 'QA-CF-STAFF')->value('id');
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $staffId, 'custom_field_id' => $staffFieldId, 'field_value' => 'Art,Music']);
        $this->getJson($hr.'staff?q=QA-CF-STAFF')->assertOk()->assertJsonPath('rows.0.custom.'.$staffField, 'Art,Music');
        $this->post($hr.'staff?ref='.$staffRef, $staff + ['_method' => 'PATCH', 'custom' => [$staffField => ['Music']]], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('custom_field_values', ['belong_table_id' => $staffId, 'custom_field_id' => $staffFieldId, 'field_value' => 'Music']);

        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->delete();
        $this->getJson(self::PATH)->assertForbidden();
        $category = DB::table('permission_category')->where('short_code', 'custom_fields')->first();
        DB::table('roles_permissions')->insert(['role_id' => 2, 'perm_cat_id' => $category->id, 'can_view' => 1]);
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'actions');
        $this->postJson(self::PATH, $this->payload())->assertForbidden();
        $this->patchJson(self::PATH.'/order', ['group' => 'students', 'order' => [$first], 'confirmed' => true])->assertForbidden();
    }
}
