<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class ResourceReportTest extends SchoolTestCase
{
    public function test_inventory_and_library_reports(): void
    {
        $base = '/api/reports/resources/';
        $this->getJson($base.'stock')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('books')->insert(['id' => 11, 'book_title' => 'QA Book', 'book_no' => 'B001', 'qty' => 3, 'postdate' => '2026-12-01']);
        DB::table('students')->insert(['id' => 11, 'firstname' => 'QA Student', 'admission_no' => 'A001', 'is_active' => 'yes']);
        DB::table('libarary_members')->insert(['id' => 11, 'member_type' => 'student', 'member_id' => 11, 'library_card_no' => 'C001']);
        DB::table('book_issues')->insert([
            ['id' => 11, 'book_id' => 11, 'member_id' => 11, 'issue_date' => '2026-12-01', 'duereturn_date' => '2026-12-10', 'return_date' => null, 'is_returned' => 0],
            ['id' => 12, 'book_id' => 11, 'member_id' => 11, 'issue_date' => '2026-11-01', 'duereturn_date' => '2026-11-10', 'return_date' => '2026-11-08', 'is_returned' => 1],
        ]);
        $this->getJson($base.'book-issue?member_type=student')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Book title', 'QA Book');
        $this->getJson($base.'book-issue?member_type=teacher')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($base.'book-due?from=2026-12-09&to=2026-12-11')->assertOk()->assertJsonPath('total', 1);
        $this->getJson($base.'book-due?from=2026-12-11')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($base.'book-inventory')->assertOk()->assertJsonPath('rows.0.Available', 2)->assertJsonPath('rows.0.Issued', 1);
        $this->getJson($base.'book-return')->assertOk()->assertJsonPath('rows.0.Return date', '2026-11-08');
        DB::table('item_category')->insert(['id' => 11, 'item_category' => 'QA Category']);
        DB::table('item')->insert(['id' => 11, 'item_category_id' => 11, 'name' => 'QA Item']);
        DB::table('item_supplier')->insert(['id' => 11, 'item_supplier' => 'QA Supplier']);
        DB::table('item_store')->insert(['id' => 11, 'item_store' => 'QA Store']);
        DB::table('item_stock')->insert(['item_id' => 11, 'supplier_id' => 11, 'store_id' => 11, 'quantity' => 10, 'date' => '2026-12-01', 'purchase_price' => '20']);
        $staff = DB::table('staff')->value('id');
        DB::table('item_issue')->insert(['item_id' => 11, 'item_category_id' => 11, 'issue_to' => $staff, 'issue_by' => $staff, 'quantity' => 3, 'issue_date' => '2026-12-03', 'is_returned' => 1, 'note' => 'QA note']);
        $this->getJson($base.'stock')->assertOk()->assertJsonPath('rows.0.Available quantity', 7)->assertJsonPath('rows.0.Total issued', 3);
        $this->getJson($base.'add-item?from=2026-12-01&to=2026-12-01')->assertOk()->assertJsonPath('rows.0.Quantity', 10);
        $this->getJson($base.'issue-item?q=QA%20note')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Quantity', 3);
        foreach (['book-issue', 'book-due', 'book-inventory', 'book-return', 'stock', 'add-item', 'issue-item'] as $kind) {
            $this->get($base.$kind.'/export/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get($base.$kind.'/export/xlsx')->assertOk();
        }
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (['book-issue', 'book-due', 'book-inventory', 'book-return', 'stock', 'add-item', 'issue-item'] as $kind) {
            $this->getJson($base.$kind)->assertForbidden();

        }
        $this->getJson($base.'stock/export/pdf')->assertForbidden();
        $this->getJson($base.'book-issue/export/pdf')->assertForbidden();
        $this->assertDatabaseCount('book_issues', 2);
        $this->assertDatabaseCount('item_stock', 1);
    }
}
