<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class HumanResourceReportTest extends SchoolTestCase
{
    private function endpoint(string $kind, array $filters = []): string
    {
        return '/api/reports/human-resource/'.$kind.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_hr_report_filters_permissions_and_exports(): void
    {
        $this->getJson($this->endpoint('staff'))->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $admin = DB::table('staff')->first();
        $p = '/api/hr/workspace/';
        $post = fn ($key, $body) => $this->postJson($p.$key, $body + ['confirmed' => true]);
        $department = $post('departments', ['department_name' => 'QA Department'])->assertOk()->json('ref');
        $designation = $post('designations', ['designation' => 'QA Designation'])->assertOk()->json('ref');
        $role = array_search('Teacher', $this->getJson($p.'staff')->assertOk()->json('roles'), true);
        $staff = [
            'employee_id' => 'REPORT-QA', 'name' => 'Report', 'surname' => 'Employee', 'email' => 'reports@example.test',
            'contact_no' => '9000000000', 'gender' => 'Female', 'dob' => '1990-01-01', 'date_of_joining' => '2020-01-01',
            'department' => $department, 'designation' => $designation, 'role_ref' => $role, 'father_name' => 'QA Parent', 'basic_salary' => 3000,
        ];
        $reference = $post('staff', $staff)->assertOk()->json('ref');
        $staffId = DB::table('staff')->where('employee_id', 'REPORT-QA')->value('id');
        $field = DB::table('custom_fields')->insertGetId(['name' => 'QA Certification', 'belong_to' => 'staff', 'type' => 'input', 'visible_on_table' => 1, 'is_active' => 1, 'weight' => 1]);
        DB::table('custom_field_values')->insert(['belong_table_id' => $staffId, 'custom_field_id' => $field, 'field_value' => 'QA Award']);
        $data = $this->getJson($this->endpoint('staff', ['role' => $role, 'designation' => $designation, 'from' => '2020-01-01', 'to' => '2020-01-01']))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('rows.0.Staff ID', 'REPORT-QA')->assertJsonPath('rows.0.Father name', 'QA Parent')->assertJsonPath('rows.0.Department', 'QA Department')->json();
        $this->assertSame('QA Award', $data['rows'][0]['Custom: QA Certification']);
        $this->assertNotContains('password', $data['headers']);
        $this->getJson($this->endpoint('staff', ['role' => '1']))->assertNotFound();
        $this->getJson($this->endpoint('staff', ['staff_status' => 'inactive']))->assertOk()->assertJsonPath('total', 0);
        $this->get($this->endpoint('staff/export/xlsx', ['q' => 'REPORT-QA']))->assertOk();
        $pay = ['staff_id' => $staffId, 'basic' => '3000.00', 'total_allowance' => '100.00', 'total_deduction' => '20.00', 'leave_deduction' => 0, 'tax' => '40.00', 'net_salary' => '3040.00', 'status' => 'paid', 'month' => 'January', 'year' => '2026', 'payment_mode' => 'Cash', 'payment_date' => '2026-01-31', 'remark' => ''];
        DB::table('staff_payslip')->insert($pay);
        DB::table('staff_payslip')->insert(array_replace($pay, ['month' => 'February', 'status' => 'generated']));
        $this->getJson($this->endpoint('payroll', ['year' => 2026, 'role' => $role]))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Payment mode', 'Cash')->assertJsonPath('totals.Gross salary', '3080.00')->assertJsonPath('totals.Net salary', '3040.00');
        $this->getJson($this->endpoint('payroll', ['year' => 2026, 'month' => 'February']))->assertOk()->assertJsonPath('total', 0);
        $this->get($this->endpoint('payroll/export/pdf', ['year' => 2026]))->assertOk();
        $type = DB::table('leave_types')->insertGetId(['type' => 'QA Leave', 'is_active' => 'yes']);
        $leave = ['staff_id' => $staffId, 'leave_type_id' => $type, 'leave_from' => '2026-12-01', 'leave_to' => '2026-12-01', 'leave_days' => '0.5', 'employee_remark' => 'QA', 'admin_remark' => '', 'status' => 'approved', 'document_file' => '', 'date' => '2026-11-20', 'half_day_leave' => 'yes'];
        DB::table('staff_leave_request')->insert($leave);
        DB::table('staff_leave_request')->insert(array_replace($leave, ['staff_id' => $admin->id, 'status' => 'pending', 'leave_days' => '1', 'half_day_leave' => 'no']));
        $this->getJson($this->endpoint('leave-request', ['staff' => $reference, 'leave_status' => 'approved']))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Half day', 'Yes')->assertJsonPath('rows.0.Leave type', 'QA Leave');
        $this->getJson($this->endpoint('leave-request', ['joining_date' => '2020-01-01', 'from' => '2026-12-02']))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->endpoint('my-leave', ['staff' => $reference]))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Status', 'Pending');
        $content = $this->get($this->endpoint('my-leave/export/xlsx'))->assertOk()->getContent();
        $file = tempnam(sys_get_temp_dir(), 'hr-report-');
        try {
            file_put_contents($file, $content);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('Pending', $xml);
            $this->assertStringNotContainsString('REPORT-QA', $xml);
            $zip->close();
        } finally {
            unlink($file);
        }
        DB::table('staff_roles')->where('staff_id', $admin->id)->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (['staff', 'payroll', 'leave-request', 'my-leave'] as $kind) {
            $this->getJson($this->endpoint($kind))->assertForbidden();
            $this->getJson($this->endpoint($kind.'/export/pdf'))->assertForbidden();
        }
        $this->assertDatabaseCount('staff_leave_request', 2);
        $this->assertDatabaseCount('staff_payslip', 2);
    }
}
