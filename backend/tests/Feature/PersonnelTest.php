<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class PersonnelTest extends SchoolTestCase
{
    public function test_hr_workflows(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $base = '/api/hr/';
        $post = fn ($key, $data) => $this->postJson($base.$key, $data + ['_session' => 22]);
        $post('departments', ['department_name' => 'Science'])->assertCreated();
        $post('designations', ['designation' => 'Teacher'])->assertCreated();
        $staff = ['employee_id' => 'EMP2', 'name' => 'Alice', 'surname' => 'Smith', 'email' => 'alice@example.test', 'contact_no' => '9000000000', 'dob' => '1990-03-02', 'date_of_joining' => '2020-01-01', 'department' => 1, 'designation' => 1, 'is_active' => 1];
        $id = $post('staff', $staff)->assertCreated()->json('id');
        $post('staff', $staff)->assertUnprocessable();
        $this->deleteJson($base.'departments/1')->assertUnprocessable();
        $post('roles', ['staff_id' => $id, 'role_id' => 7])->assertUnprocessable();
        $post('roles', ['staff_id' => $id, 'role_id' => 2])->assertCreated();
        $post('attendance-types', ['type' => 'Present', 'key_value' => 'P'])->assertCreated();
        $mark = ['date' => today()->toDateString(), 'staff_id' => $id, 'staff_attendance_type_id' => 1];
        $post('attendance', $mark)->assertCreated();
        $post('attendance', $mark)->assertUnprocessable();
        $post('leave-types', ['type' => 'Annual'])->assertCreated();
        $post('allowances', ['staff_id' => 1, 'leave_type_id' => 1, 'alloted_leave' => 3])->assertCreated();
        $leave = ['leave_type_id' => 1, 'leave_from' => '2026-02-01', 'leave_to' => '2026-02-02', 'employee_remark' => 'Personal'];
        $post('requests', $leave)->assertCreated();
        $post('requests', $leave)->assertUnprocessable();
        $this->patchJson($base.'leave/1', ['staff_id' => 1, '_session' => 22, 'status' => 'approved'] + $leave)->assertUnprocessable();
        DB::table('staff_leave_request')->where('id', 1)->update(['staff_id' => $id]);
        $this->patchJson($base.'leave/1', ['staff_id' => $id, '_session' => 22, 'status' => 'approved'] + $leave)->assertOk();
        $pay = ['staff_id' => $id, 'month' => 'February', 'year' => 2026, 'basic' => '3000.50', 'total_allowance' => 100, 'total_deduction' => 20, 'tax' => 40, 'leave_deduction' => 10, 'status' => 'generated', 'payment_mode' => 'Cash', 'payment_date' => today()->toDateString()];
        $post('payroll', $pay)->assertCreated();
        $post('payroll', $pay)->assertUnprocessable();
        $this->patchJson($base.'payroll/1', ['status' => 'paid'] + $pay)->assertOk();
        $this->getJson($base.'payroll')->assertOk()->assertJsonPath('rows.0._document.Net salary', '3040.50');
        $this->deleteJson($base.'payroll/1')->assertUnprocessable();
        foreach (['departments', 'designations', 'roles', 'staff', 'attendance', 'leave', 'requests', 'allowances'] as $key) {
            $this->getJson($base.$key)->assertOk();
        }
    }
}
