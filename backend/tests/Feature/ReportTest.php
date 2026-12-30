<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class ReportTest extends SchoolTestCase
{
    public function test_reports_and_exports(): void
    {
        $this->admin();
        $base = '/api/reports/';
        $this->getJson($base.'export/reports/staff/pdf')->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Test student', 'admission_no' => '001', 'class_section_id' => 1])->assertCreated();
        // Simulate an unsafe legacy record to keep export escaping covered.
        DB::table('students')->where('admission_no', '001')->update(['firstname' => '=1+1']);
        DB::table('attendence_type')->insert(['id' => 1, 'type' => 'Present']);
        DB::table('student_attendences')->insert(['student_session_id' => 1, 'date' => '2026-01-02', 'attendence_type_id' => 1]);
        $this->getJson($base.'attendance?from=2026-01-03')->assertJsonCount(0, 'rows');
        $this->getJson($base.'attendance')->assertJsonPath('totals.Present', 1);
        $this->getJson($base.'students')->assertJsonPath('rows.0.Admission', '001');
        foreach (['staff', 'staff-attendance', 'payroll'] as $key) {
            $this->getJson($base.$key)->assertOk();
        }
        $pdf = $this->getJson($base.'export/reports/staff/pdf')->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $xlsx = $this->getJson($base.'export/reports/students/xlsx')->assertOk()->getContent();
        $file = tempnam(sys_get_temp_dir(), 'qa-');
        try {
            file_put_contents($file, $xlsx);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('=1+1', $sheet);
            $this->assertStringNotContainsString('<f>', $sheet);
            $zip->close();
        } finally {
            unlink($file);
        }
        $this->getJson($base.'export/hr/staff/pdf')->assertNotFound();
        DB::table('student_session')->where('id', 1)->update(['is_leave' => 1]);
        $this->getJson($base.'students')->assertJsonCount(0, 'rows');
        $this->getJson($base.'attendance')->assertJsonPath('totals.Present', 1);
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        $this->getJson($base.'export/reports/staff/pdf')->assertForbidden();
    }
}
