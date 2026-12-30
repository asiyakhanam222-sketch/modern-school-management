<?php

namespace App\Models;

use App\Http\Requests\RecordRules;

class FinanceRecord extends SchoolRecord
{
    // Table, permission, field specifications, session scope, actions, unique combinations, session guard.
    public static function definitions(): array
    {
        $crud = ['add', 'edit', 'delete'];
        $description = ['Description', 'nullable|string|max:255'];
        $name = ['Name', 'required|string|max:50'];
        $code = ['Code', 'required|string|max:100'];
        $amount = ['Amount', 'required|numeric|gt:0|'.RecordRules::MONEY];
        $student = ['Enrollment', 'required|integer', 'students'];
        $trade = ['name' => $name, 'date' => ['Date', 'required|date_format:Y-m-d|before_or_equal:today'], 'amount' => $amount, 'invoice_no' => ['Invoice number', 'nullable|string|max:200'], 'note' => ['Note', 'nullable|string|max:2000']];

        return [
            'groups' => ['fee_groups', 'fees_group', ['name' => ['Name','required|string|max:200'], 'description' => ['Description','nullable|string|max:4000']], false, $crud, ['name']],
            'types' => ['feetype', 'fees_type', ['type' => $name, 'code' => $code, 'description' => $description], false, $crud, ['code']],
            'structures' => ['fee_groups_feetype', 'fees_master', ['fee_groups_id' => ['Fee group', 'required|integer', 'groups'], 'feetype_id' => ['Fee type', 'required|integer', 'types'], 'amount' => $amount, 'due_date' => ['Due date', 'required|date_format:Y-m-d'],
                'fine_type'=>['Fine type','nullable|string','fine-types'], 'fine_percentage'=>['Fine percentage','nullable|numeric|min:0|max:100|'.RecordRules::MONEY],
                'fine_amount'=>['Fine amount','nullable|numeric|min:0|'.RecordRules::MONEY], 'fine_per_day'=>['Fine per day','nullable|boolean']], true, $crud, ['fee_groups_id,feetype_id']],
            'assignments' => ['student_fees_master', 'fees_group_assign', ['student_session_id' => $student, 'fee_session_group_id' => ['Fee structure', 'required|integer', 'structures']], false, ['add', 'delete'], ['student_session_id,fee_session_group_id'], true],
            'discounts' => ['fees_discounts', 'fees_discount', ['name' => ['Name','required|string|max:100'], 'code' => $code, 'type' => ['Concession type', 'required|string', 'methods'], 'amount' => ['Fixed amount', 'nullable|numeric|gt:0|'.RecordRules::MONEY], 'percentage' => ['Percentage', 'nullable|numeric|gt:0|max:100|'.RecordRules::MONEY], 'discount_limit' => ['Uses per student', 'required|integer|min:1|max:9999'], 'expire_date' => ['Expiry', 'required|date_format:Y-m-d'], 'description'=>['Description','nullable|string|max:4000']], true, $crud, ['code']],
            'concessions' => ['student_fees_discounts', 'fees_discount_assign', ['student_session_id' => $student, 'fees_discount_id' => ['Discount', 'required|integer', 'discounts']], false, ['add', 'delete'], ['student_session_id,fees_discount_id'], true],
            'income-heads' => ['income_head', 'income_head', ['income_category' => ['Income head','required|string|max:255'], 'description' => $description], false, $crud, ['income_category']],
            'expense-heads' => ['expense_head', 'expense_head', ['exp_category' => ['Expense head','required|string|max:50'], 'description' => ['Description','nullable|string|max:4000']], false, $crud, ['exp_category']],
            'income' => ['income', 'income', ['income_head_id' => ['Income head', 'required|integer', 'income-heads']] + $trade, false, $crud],
            'expenses' => ['expenses', 'expense', ['exp_head_id' => ['Expense head', 'required|integer', 'expense-heads']] + $trade, false, $crud],
        ];
    }
}
