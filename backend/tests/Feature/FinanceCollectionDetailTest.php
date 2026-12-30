<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FinanceCollectionDetailTest extends SchoolTestCase
{
    public function test_legacy_student_collection_search_atomic_batch_and_receipt_lookup(): void
    {
        $base = '/api/finance-collection/';
        $this->getJson($base.'students')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id'=>100,'class'=>'Five'],['id'=>101,'class'=>'Six']]);
        DB::table('sections')->insert([['id'=>100,'section'=>'A'],['id'=>101,'section'=>'B']]);
        DB::table('class_sections')->insert([['id'=>100,'class_id'=>100,'section_id'=>100],['id'=>101,'class_id'=>101,'section_id'=>101]]);
        $s1 = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Sample','lastname'=>'Alpha','admission_no'=>'TEST-101','class_section_id'=>100])->assertCreated()->json('id');
        $s2 = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Sample','lastname'=>'Beta','admission_no'=>'TEST-102','class_section_id'=>101])->assertCreated()->json('id');
        $e1 = DB::table('student_session')->where('student_id',$s1)->value('id');
        $e2 = DB::table('student_session')->where('student_id',$s2)->value('id');

        $this->getJson($base.'students?class_id=100&pair=100&q=Sample')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.enrollment',$e1);
        $this->getJson($base.'students?q=Sample%20Alpha')->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'students?class_id=100&pair=101')->assertUnprocessable();
        $this->getJson($base.'students/'.$e1.'?session=99999')->assertConflict();

        DB::table('fee_groups')->insert(['id'=>100,'name'=>'School fees']);
        DB::table('feetype')->insert([['id'=>100,'type'=>'Tuition','code'=>'TUI'],['id'=>101,'type'=>'Library','code'=>'LIB']]);
        DB::table('fee_groups_feetype')->insert([
            ['id'=>100,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>100,'session_id'=>22,'amount'=>'100.00','due_date'=>'2026-01-05'],
            ['id'=>101,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>101,'session_id'=>22,'amount'=>'50.00','due_date'=>'2026-02-05'],
        ]);
        DB::table('student_fees_master')->insert([
            ['id'=>100,'student_session_id'=>$e1,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0],
            ['id'=>101,'student_session_id'=>$e2,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0],
        ]);
        $detail = $base.'students/'.$e1.'?session=22';
        $this->getJson($detail)->assertOk()->assertJsonCount(2,'rows')->assertJsonPath('student.admission_no','TEST-101')->assertJsonPath('rows.0.Fee code','TUI')->assertJsonPath('totals.Outstanding','150.00')->assertJsonPath('totals.Assigned fees','150.00');
        $url = $base.'students/'.$e1.'/collect';
        $payment1=['master'=>100,'line'=>100,'revision'=>0,'amount'=>'100.00','fine'=>'2.00'];
        $payment2=['master'=>100,'line'=>101,'revision'=>0,'amount'=>'25.00','fine'=>'0.00'];
        $batch=['session'=>22,'mode'=>'Cash','description'=>'Test receipt','payments'=>[$payment1,$payment2]];
        $this->postJson($url,['payments'=>[$payment1,['amount'=>'1000.00']+$payment2]]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['payments'=>[$payment1,$payment1]]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['payments'=>[['master'=>101]+$payment1]]+$batch)->assertNotFound();
        $this->postJson($url,['payments'=>[['mode'=>'Unsafe override']+$payment1]]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['date'=>today()->addDay()->toDateString()]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,$batch)->assertCreated()->assertJsonCount(2,'receipts');
        $this->postJson($url,$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',2);
        $this->getJson($detail)->assertOk()->assertJsonCount(2,'rows')->assertJsonPath('rows.0.Balance','0.00')->assertJsonPath('rows.0._payment',null)
            ->assertJsonPath('rows.1.Balance','25.00')->assertJsonPath('totals.Outstanding','25.00')->assertJsonCount(2,'receipts');
        $this->getJson($base.'receipts?payment_id=1%2F1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.Receipt','1/1')->assertJsonPath('totals.Received','102.00')->assertJsonPath('rows.0.Class / section','Five / A');
        $this->getJson($base.'receipts?payment_id=1%2F1&pair=101')->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'receipts?q=Sample%20Alpha&mode=Cash&status=Posted')->assertOk()->assertJsonPath('total',2)->assertJsonPath('totals.Received','127.00');
        $date = today()->toDateString();
        $this->getJson($base.'receipts?from='.$date.'&to='.$date)->assertOk()->assertJsonPath('total',2);
        $older = today()->subDay()->toDateString();
        $this->getJson($base.'receipts?to='.$older)->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'receipts?from='.$date.'&to='.$older)->assertUnprocessable();
        $this->getJson($base.'receipts?payment_id=bad')->assertUnprocessable();
        $this->postJson('/api/finance/receipts/1/1/void',['session'=>22,'reason'=>'Synthetic duplicate'])->assertOk();
        $this->getJson($base.'receipts?payment_id=1%2F1&status=Void')->assertOk()->assertJsonPath('rows.0.Status','Void')->assertJsonPath('rows.0._void',null)->assertJsonPath('totals.Received','0.00');
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.0.Balance','100.00');

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.'receipts?payment_id=1%2F1')->assertForbidden();
        $this->getJson($detail)->assertForbidden();
    }

    public function test_transport_and_regular_payments_are_collected_atomically_and_voided(): void
    {
        $base = '/api/finance-collection/';
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>100,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>100,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>100,'class_id'=>100,'section_id'=>100]);
        $s1 = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Mixed','admission_no'=>'MIX-1','class_section_id'=>100])->assertCreated()->json('id');
        $s2 = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Other','admission_no'=>'MIX-2','class_section_id'=>100])->assertCreated()->json('id');
        $e1 = DB::table('student_session')->where('student_id',$s1)->value('id');
        $e2 = DB::table('student_session')->where('student_id',$s2)->value('id');
        DB::table('fee_groups')->insert(['id'=>100,'name'=>'School fees']);
        DB::table('feetype')->insert(['id'=>100,'type'=>'Tuition']);
        DB::table('fee_groups_feetype')->insert(['id'=>100,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>100,'session_id'=>22,'amount'=>'100.00','due_date'=>'2026-01-05']);
        DB::table('student_fees_master')->insert(['id'=>100,'student_session_id'=>$e1,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0]);
        DB::table('route_pickup_point')->insert(['id'=>100,'session_id'=>22,'fees'=>'40.00']);
        DB::table('transport_feemaster')->insert(['id'=>100,'session_id'=>22,'month'=>'January','due_date'=>'2026-02-05','fine_type'=>'none','fine_amount'=>'0.00','fine_percentage'=>'0.00']);
        DB::table('student_transport_fees')->insert([
            ['id'=>100,'student_session_id'=>$e1,'transport_feemaster_id'=>100,'route_pickup_point_id'=>100],
            ['id'=>101,'student_session_id'=>$e2,'transport_feemaster_id'=>100,'route_pickup_point_id'=>100],
        ]);
        $detail = $base.'students/'.$e1.'?session=22';
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.1.Group','Transport')->assertJsonPath('rows.1._payment.transport',100)->assertJsonPath('totals.Outstanding','140.00');
        $url = $base.'students/'.$e1.'/collect';
        $regular = ['master'=>100,'line'=>100,'revision'=>0,'amount'=>'30.00','fine'=>'0.00'];
        $transport = ['transport'=>100,'revision'=>0,'amount'=>'20.00','fine'=>'1.00'];
        $batch = ['session'=>22,'mode'=>'Cash','payments'=>[$regular,$transport]];
        $this->postJson($url,['payments'=>[$regular,['amount'=>'100.00']+$transport]]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['payments'=>[$regular,['transport'=>101]+$transport]]+$batch)->assertNotFound();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['payments'=>[$transport,$transport]]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->postJson($url,['payments'=>[['master'=>100,'line'=>100]+$transport]]+$batch)->assertUnprocessable();
        $this->postJson($url,['payments'=>[['discount'=>1]+$transport]]+$batch)->assertUnprocessable();
        DB::table('students')->where('id',$s1)->update(['admission_date'=>today()->subDays(2)->toDateString()]);
        $this->postJson($url,['date'=>today()->subDays(3)->toDateString()]+$batch)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $paidDate=today()->subDay()->toDateString();
        $receipts = $this->postJson($url,['date'=>$paidDate]+$batch)->assertCreated()->assertJsonCount(2,'receipts')->json('receipts');
        $this->getJson($base.'receipts?from='.$paidDate.'&to='.$paidDate)->assertOk()->assertJsonPath('total',2);
        $this->getJson($base.'receipts?payment_id='.urlencode($receipts[1]))->assertOk()->assertJsonPath('rows.0.Date',$paidDate);
        $this->assertDatabaseHas('student_fees_deposite',['student_transport_fee_id'=>100,'student_fees_master_id'=>null]);
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.0.Balance','70.00')->assertJsonPath('rows.1.Balance','20.00')->assertJsonPath('rows.1.Fine','1.00');
        $this->postJson('/api/finance/collect/transport',['session'=>22,'transport'=>100,'mode'=>'Cash','revision'=>1,'amount'=>'20.00','fine'=>'0.00'])->assertCreated();
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.1.Balance','0.00')->assertJsonPath('rows.1._payment',null);
        $this->getJson($base.'receipts?payment_id='.urlencode($receipts[1]))->assertOk()->assertJsonPath('rows.0.Group','Transport')->assertJsonPath('rows.0._void',1);
        $this->postJson('/api/finance/receipts/'.$receipts[1].'/void',['session'=>22,'reason'=>'Synthetic updated receipt'])->assertOk();
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.1.Balance','20.00');
    }
}
