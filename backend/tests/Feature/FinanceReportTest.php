<?php

namespace Tests\Feature;

use App\Http\Controllers\FinanceReportController;
use Illuminate\Support\Facades\DB;

class FinanceReportTest extends SchoolTestCase
{
    private function endpoint(string $kind, array $filters = []): string
    {
        return '/api/reports/finance/'.$kind.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_finance_reports_and_exports_are_scoped_read_only(): void
    {
        $this->getJson($this->endpoint('income'))->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 100, 'class' => 'QA Class']);
        DB::table('sections')->insert(['id' => 100, 'section' => 'QA A']);
        DB::table('class_sections')->insert(['id' => 100, 'class_id' => 100, 'section_id' => 100]);
        $student = $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'QA Student', 'admission_no' => 'QA-FIN', 'class_section_id' => 100])->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id', $student)->value('id');
        DB::table('fee_groups')->insert(['id' => 100, 'name' => 'QA Fees']);
        DB::table('feetype')->insert(['id' => 100, 'type' => 'QA Tuition', 'code' => 'QA']);
        DB::table('fee_groups_feetype')->insert(['id' => 100, 'fee_session_group_id' => 100, 'fee_groups_id' => 100, 'feetype_id' => 100, 'session_id' => 22, 'amount' => '100.00', 'due_date' => '2026-01-05', 'fine_type' => 'fix', 'fine_amount' => '5.00']);
        DB::table('student_fees_master')->insert(['id' => 100, 'student_session_id' => $enrollment, 'fee_session_group_id' => 100, 'amount' => '0.00', 'is_system' => 0]);
        $staff = DB::table('staff')->value('id');
        $entries = [
            1 => ['date' => '2026-01-10', 'amount' => '25.00', 'amount_discount' => '5.00', 'amount_fine' => '1.00', 'payment_mode' => 'Cash', 'received_by' => $staff],
            2 => ['date' => '2026-01-10', 'amount' => '20.00', 'amount_discount' => '0.00', 'amount_fine' => '0.00', 'payment_mode' => 'Razorpay', 'description' => 'QA transaction'],
            3 => ['date' => '2026-01-10', 'amount' => '0.00', 'amount_discount' => '0.00', 'amount_fine' => '0.00', 'payment_mode' => 'Cash', 'voided_at' => '2026-01-11'],
        ];
        DB::table('student_fees_deposite')->insert(['student_fees_master_id' => 100, 'fee_groups_feetype_id' => 100, 'amount_detail' => json_encode($entries)]);
        $head = DB::table('income_head')->insertGetId(['income_category' => 'QA Income', 'is_deleted' => 'no']);
        $expenseHead = DB::table('expense_head')->insertGetId(['exp_category' => 'QA Expense', 'is_deleted' => 'no']);
        DB::table('income')->insert(['income_head_id' => $head, 'name' => 'QA In', 'date' => '2026-01-10', 'amount' => '100.10', 'is_deleted' => 'no']);
        DB::table('expenses')->insert(['exp_head_id' => $expenseHead, 'name' => 'QA Out', 'date' => '2026-01-11', 'amount' => '25.05', 'is_deleted' => 'no']);
        DB::table('staff_payslip')->insert(['staff_id' => $staff, 'basic' => '3000.00', 'total_allowance' => '100.00', 'total_deduction' => '20.00', 'tax' => '40.00', 'net_salary' => '3040.00', 'status' => 'paid', 'month' => 'January', 'year' => '2026', 'payment_mode' => 'Cash', 'payment_date' => '2026-01-31']);
        $application = DB::table('online_admissions')->insertGetId(['class_section_id' => 100, 'reference_no' => 'QA-APP', 'firstname' => 'QA Applicant']);
        DB::table('online_admission_payment')->insert(['online_admission_id' => $application, 'paid_amount' => '150.00', 'payment_mode' => 'Cash', 'date' => '2026-01-10', 'transaction_id' => 'QA-TXN']);

        $period = ['search_type' => 'period', 'from' => '2026-01-01', 'to' => '2026-01-31'];
        $meta = $this->getJson($this->endpoint('fees-statement'))->assertOk()->assertJsonPath('total', 0)->json('options');
        $class = collect($meta['class'])->firstWhere('name', 'QA Class')['ref'];
        $section = collect($meta['section'])->firstWhere('name', 'QA A')['ref'];
        $student = collect($meta['student'])->first()['ref'];
        $pair = compact('class', 'section');
        $this->getJson($this->endpoint('fees-statement', $pair + compact('student')))->assertOk()->assertJsonPath('totals.Balance', '50.00');
        $this->getJson($this->endpoint('balance-statement', $pair))->assertOk()->assertJsonPath('totals.Balance', '50.00');
        $this->getJson($this->endpoint('balance-remarks', $pair))->assertOk()->assertJsonPath('rows.0.Remark', '');
        $this->getJson($this->endpoint('balance-fees', $pair + ['fee_status' => 'balance']))->assertOk()->assertJsonPath('totals.Paid', '45.00')->assertJsonPath('totals.Balance', '50.00');
        $this->getJson($this->endpoint('due-fees', $pair + ['fee_status' => 'balance']))->assertOk()->assertJsonPath('totals.Total outstanding', '54.00');
        $this->getJson($this->endpoint('daily-collection', $period))->assertOk()->assertJsonPath('rows.0.Transactions', 0)->assertJsonPath('rows.9.Transactions', 2)->assertJsonPath('totals.Transactions', 2)->assertJsonPath('total', 31)->assertJsonPath('totals.Received', '46.00');
        $this->getJson($this->endpoint('daily-collection', $period + ['day' => '2026-01-10']))->assertOk()->assertJsonPath('total', 2);
        $collection = $this->getJson($this->endpoint('fee-collections', $period + $pair + ['group_by' => 'mode']))->assertOk()->assertJsonPath('totals.Received', '46.00')->json();
        $feeType = collect($collection['options']['fee_type'])->firstWhere('name', 'QA Tuition (QA)')['ref'];
        $this->getJson($this->endpoint('fee-collections', $period + ['fee_type' => $feeType]))->assertOk()->assertJsonPath('total', 2);
        $this->getJson($this->endpoint('online-fees', $period))->assertOk()->assertJsonPath('totals.Received', '20.00');
        $this->getJson($this->endpoint('cash-balance', $period))->assertOk()->assertJsonPath('totals.Overall balance', '75.05');
        $this->getJson($this->endpoint('finance-payroll', $period))->assertOk()->assertJsonPath('totals.Net salary', '3040.00');
        $this->getJson($this->endpoint('admission-fees', $period))->assertOk()->assertJsonPath('totals.Amount', '150.00');
        foreach (['income' => '100.10', 'expense' => '25.05', 'income-group' => '100.10', 'expense-group' => '25.05'] as $kind => $amount) {
            $this->getJson($this->endpoint($kind, $period))->assertOk()->assertJsonPath('totals.Amount', $amount);
        }
        foreach (array_keys(FinanceReportController::GRANTS) as $kind) {
            $filters = match ($kind) {
                'balance-statement', 'balance-remarks' => $pair,
                'fees-statement' => $pair + compact('student'),
                'balance-fees', 'due-fees' => $pair + ['fee_status' => 'balance'],
                default => $period,
            };
            $this->get($this->endpoint($kind.'/export/xlsx', $filters))->assertOk();
        }
        $this->get($this->endpoint('daily-collection/export/pdf', $period))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson($this->endpoint('fees-statement', $pair + ['student' => '1']))->assertNotFound();
        $this->assertSame(json_encode($entries), DB::table('student_fees_deposite')->value('amount_detail'));
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (array_keys(FinanceReportController::GRANTS) as $kind) {
            $this->getJson($this->endpoint($kind))->assertForbidden();
        }
    }
}
