<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FinanceTest extends SchoolTestCase
{
    private function add(string $path, array $data): int
    {
        $id = $this->postJson('/api/finance/'.$path, $data + ['_session' => 22])->assertCreated()->json('id');
        $this->getJson('/api/finance/'.$path)->assertOk()->assertJsonPath('rows.0.id', $id);

        return $id;
    }

    public function test_collection(): void
    {
        $this->getJson('/api/finance/groups')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $section = $this->postJson('/api/academics/sections', ['section' => 'A'])->assertCreated()->json('id');
        $this->postJson('/api/academics/classes', ['class' => 'Four', 'section_ids' => [$section]])->assertCreated();
        $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Student', 'admission_no' => 'A01', 'class_section_id' => 1])->assertCreated();
        $group = $this->add('groups', ['name' => 'Year']);
        $type = $this->add('types', ['type' => 'Tuition', 'code' => 'T']);
        $structure = ['fee_groups_id' => $group, 'feetype_id' => $type, 'amount' => '100.55', 'due_date' => '2026-01-01', '_session' => 22];
        $line = $this->add('structures', $structure);
        $this->postJson('/api/finance/structures', $structure)->assertUnprocessable();
        $master = $this->add('assignments', ['student_session_id' => 1, 'fee_session_group_id' => DB::table('fee_session_groups')->value('id')]);
        $this->patchJson('/api/finance/structures/'.$line, $structure)->assertUnprocessable();
        $discount = $this->add('discounts', ['name' => 'Merit', 'code' => 'M', 'type' => 'percentage', 'percentage' => 10, 'discount_limit' => 1, 'expire_date' => today()->addDay()->toDateString()]);
        $offer = $this->add('concessions', ['student_session_id' => 1, 'fees_discount_id' => $discount]);
        $this->getJson('/api/finance/collect')->assertOk()->assertJsonPath('totals.Outstanding', '100.55');
        $input = ['master' => $master, 'line' => $line, 'mode' => 'Cash', 'session' => 22, 'amount' => '30.01', 'revision' => 0, 'discount' => $offer, 'fine' => '2.20'];
        $this->postJson('/api/finance/collect', ['amount' => 101] + $input)->assertUnprocessable();
        $this->postJson('/api/finance/collect', $input)->assertCreated()->assertJsonPath('receipt', '1/1');
        $this->postJson('/api/finance/collect', $input)->assertUnprocessable();
        $this->postJson('/api/finance/collect', ['revision' => 1] + $input)->assertUnprocessable();
        $this->getJson('/api/finance/dues')->assertOk()->assertJsonPath('totals.Outstanding', '60.48');
        $this->postJson('/api/finance/collect', ['revision' => 1, 'amount' => '60.48', 'discount' => null, 'fine' => 0] + $input)->assertCreated()->assertJsonPath('receipt', '1/2');
        $this->getJson('/api/finance/collections')->assertOk()->assertJsonPath('totals.Received', '92.69')->assertJsonPath('totals.Discounts', '10.06');
        $this->getJson('/api/finance/history')->assertJsonCount(2, 'receipts');
        $this->deleteJson('/api/finance/assignments/'.$master, ['_session' => 22])->assertUnprocessable();
        $this->getJson('/api/finance/dues')->assertJsonCount(0, 'rows');
        $this->assertDatabaseCount('student_fees_deposite', 1);
        $url = '/api/finance/receipts/1/1/void';
        $void = ['reason' => 'Duplicate entry', 'session' => 22];
        $this->postJson($url, $void)->assertOk();
        $this->postJson($url, $void)->assertUnprocessable();
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding', '40.07');
        $this->getJson('/api/finance/collections')->assertJsonPath('totals.Received', '60.48');
        $this->assertDatabaseCount('student_applied_discounts', 0);
        $this->assertStringContainsString('original', DB::table('student_fees_deposite')->value('amount_detail'));
    }

    public function test_cash(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $head = $this->postJson('/api/finance/income-heads',['income_category'=>'Misc'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $this->getJson('/api/finance/income-heads')->assertOk()->assertJsonMissingPath('rows.0.id');
        $expense = $this->postJson('/api/finance/expense-heads',['exp_category'=>'Bills'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $row = ['name' => 'Item', 'date' => today()->toDateString(), 'amount' => '135.40'];
        $this->postJson('/api/finance/income', $row + ['head_ref' => $head])->assertCreated()->assertJsonMissingPath('id');
        $this->getJson('/api/finance/income')->assertOk()->assertJsonMissingPath('rows.0.id');
        $ref = $this->postJson('/api/finance/expenses',$row+['head_ref'=>$expense])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $query='?'.http_build_query(['ref'=>$ref]);
        $revision=$this->getJson('/api/finance/expenses')->assertOk()->assertJsonMissingPath('rows.0.id')->json('rows.0.revision');
        $this->patchJson('/api/finance/expenses'.$query, ['amount' => '33.20', 'head_ref' => $expense,'revision'=>$revision] + $row)->assertOk();
        $this->getJson('/api/finance/balance')->assertOk()->assertJsonPath('totals.Net excluding fees', '102.20');
        $this->deleteJson('/api/finance/expense-heads?'.http_build_query(['ref'=>$expense]))->assertUnprocessable();
        $revision=$this->getJson('/api/finance/expenses')->assertOk()->json('rows.0.revision');
        $this->deleteJson('/api/finance/expenses'.$query,['revision'=>$revision,'confirmed'=>true])->assertOk();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0]);
        $this->getJson('/api/finance/history')->assertForbidden();
        $this->postJson('/api/finance/income',$row)->assertForbidden();
    }
}
