<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HomeworkReportTest extends SchoolTestCase
{
    private function path(string $kind, array $filters = [], string $action = ''): string
    {
        return '/api/reports/homework/'.$kind.$action.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_all_four_legacy_reports_and_details(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->getJson($this->path('homework-summary'))->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        DB::table('classes')->insert(['id' => 2, 'class' => 'Six']);
        DB::table('class_sections')->insert(['id' => 2, 'class_id' => 2, 'section_id' => 1]);
        DB::table('subjects')->insert(['id' => 1, 'name' => 'Science', 'code' => 'SCI']);
        DB::table('subject_groups')->insert(['id' => 22, 'session_id' => 22, 'name' => 'Science group']);
        DB::table('subject_group_class_sections')->insert(['id' => 22, 'session_id' => 22, 'subject_group_id' => 22, 'class_section_id' => 1]);
        DB::table('subject_group_subjects')->insert(['id' => 22, 'session_id' => 22, 'subject_group_id' => 22, 'subject_id' => 1]);
        DB::table('students')->insert([
            ['id' => 1, 'firstname' => 'QA', 'admission_no' => 'ADM1', 'is_active' => 'yes'],
            ['id' => 2, 'firstname' => 'Other', 'admission_no' => 'ADM2', 'is_active' => 'yes'],
        ]);
        foreach ([1, 2] as $id) {
            DB::table('student_session')->insert(['id' => $id, 'student_id' => $id, 'class_id' => 1, 'section_id' => 1, 'session_id' => 22, 'is_leave' => 0]);
        }
        Storage::disk('local')->put('homework/task.pdf', 'fixture');
        DB::table('homework')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1, 'subject_id' => 1, 'subject_group_subject_id' => 22, 'session_id' => 22, 'homework_date' => '2026-12-01', 'submit_date' => '2026-12-02', 'evaluation_date' => '2026-12-03', 'marks' => 10, 'description' => 'Science notes', 'document' => 'homework/task.pdf']);
        DB::table('homework_evaluation')->insert(['homework_id' => 1, 'student_id' => 1, 'student_session_id' => 1, 'status' => 'completed', 'marks' => 8, 'note' => 'Good', 'date' => '2026-12-03']);
        // Duplicate imported submissions must not inflate student counts.
        DB::table('submit_assignment')->insert([['homework_id' => 1, 'student_id' => 1, 'message' => 'first'], ['homework_id' => 1, 'student_id' => 1, 'message' => 'second']]);
        DB::table('daily_assignment')->insert([
            ['id' => 1, 'student_session_id' => 1, 'subject_group_subject_id' => 22, 'title' => 'Daily notes', 'description' => 'Read', 'date' => '2026-12-01', 'remark' => 'Good', 'attachment' => 'homework/task.pdf'],
            ['id' => 2, 'student_session_id' => 1, 'subject_group_subject_id' => 22, 'title' => 'Practice', 'attachment' => null, 'description' => 'Write', 'date' => '2026-12-02', 'remark' => ''],
            ['id' => 3, 'student_session_id' => 2, 'subject_group_subject_id' => 22, 'title' => 'Outside range', 'attachment' => null, 'description' => 'Read', 'date' => '2026-11-01', 'remark' => ''],
        ]);
        $summary = $this->getJson($this->path('homework-summary'))->assertOk()
            ->assertJsonPath('rows.0.Student count', 2)->assertJsonPath('rows.0.Homework submitted', 1)
            ->assertJsonPath('rows.0.Pending students', 1)->assertJsonPath('total', 1)->json();
        $this->assertContains('Six', array_column($summary['options']['class'], 'name'));
        $filters = [];
        foreach (['class', 'section', 'group', 'course'] as $key) {
            $filters[$key] = $summary['options'][$key][0]['ref'];
        }
        $ref = $summary['rows'][0]['_ref'];
        $this->assertNotSame('1', $ref);
        $this->getJson($this->path('homework-summary', ['ref' => $ref, 'mode' => 'submitted'], '/detail'))->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.Admission no', 'ADM1');
        $this->getJson($this->path('homework-summary', ['ref' => $ref, 'mode' => 'pending'], '/detail'))->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.Admission no', 'ADM2');
        $this->getJson($this->path('homework-evaluation'))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->path('homework-evaluation', $filters))->assertOk()
            ->assertJsonPath('rows.0.Complete / incomplete', '1 / 1')->assertJsonPath('rows.0.Complete %', 50);
        $this->getJson($this->path('homework-evaluation', ['ref' => $ref], '/detail'))->assertOk()->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.1.Status', 'Completed');
        $this->get($this->path('homework-evaluation', ['ref' => $ref], '/download'))->assertOk();
        $this->getJson($this->path('homework-marks', $filters))->assertOk()->assertJsonPath('rows.0.Marks obtained', 8)->assertJsonPath('rows.0.Note', 'Good');
        $dailyFilters = $filters + ['search_type' => 'period', 'from' => '2026-12-01', 'to' => '2026-12-02'];
        $daily = $this->getJson($this->path('daily-assignment', $dailyFilters))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('rows.0.Total assignment', 2)->json('rows.0._ref');
        $details = $this->getJson($this->path('daily-assignment', $dailyFilters + ['ref' => $daily], '/detail'))->assertOk()->assertJsonCount(2, 'rows')->json('rows');
        $this->get($this->path('daily-assignment', $dailyFilters + ['ref' => $details[1]['_file']], '/download'))->assertOk();
        foreach (['homework-summary', 'homework-evaluation', 'homework-marks', 'daily-assignment'] as $kind) {
            $params = $kind === 'daily-assignment' ? $dailyFilters : $filters;
            $this->get($this->path($kind, $params, '/export/pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get($this->path($kind, $params, '/export/xlsx'))->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }
        $this->getJson($this->path('homework-summary', ['ref' => '1'], '/detail'))->assertNotFound();
        $this->getJson($this->path('daily-assignment', $filters + ['search_type' => 'period'], '/detail'))->assertUnprocessable();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (['homework-summary', 'homework-evaluation', 'daily-assignment', 'homework-marks'] as $kind) {
            $this->getJson($this->path($kind))->assertForbidden();
        }
        $this->getJson($this->path('homework-summary', ['ref' => $ref], '/detail'))->assertForbidden();
        $this->assertDatabaseCount('homework', 1);
        $this->assertDatabaseCount('daily_assignment', 3);
    }
}
