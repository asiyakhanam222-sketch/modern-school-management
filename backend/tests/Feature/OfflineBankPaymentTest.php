<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OfflineBankPaymentTest extends SchoolTestCase
{
    public function test_regular_and_transport_review_are_scoped_atomic_and_preserve_receipts(): void
    {
        $url = '/api/finance/offline-payments';
        $this->getJson($url)->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $section = $this->postJson('/api/academics/sections', ['section'=>'A'])->assertCreated()->json('id');
        $this->postJson('/api/academics/classes', ['class'=>'Six','section_ids'=>[$section]])->assertCreated();
        $student = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Offline Student','admission_no'=>'OFF-1','class_section_id'=>1])->assertCreated()->json('id');
        $other = $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Other','admission_no'=>'OFF-2','class_section_id'=>1])->assertCreated()->json('id');
        DB::table('students')->where('id',$student)->update(['mobileno'=>'9000000000','email'=>'offline-test@example.invalid']);
        $enrollment = DB::table('student_session')->where('student_id',$student)->value('id');
        $otherEnrollment = DB::table('student_session')->where('student_id',$other)->value('id');
        $group = $this->postJson('/api/finance/groups', ['name'=>'Annual','_session'=>22])->assertCreated()->json('id');
        $type = $this->postJson('/api/finance/types', ['type'=>'Tuition','code'=>'TT','_session'=>22])->assertCreated()->json('id');
        $line = $this->postJson('/api/finance/structures',['fee_groups_id'=>$group,'feetype_id'=>$type,'amount'=>'100.00',
            'due_date'=>today()->subDays(10)->toDateString(),'_session'=>22])->assertCreated()->json('id');
        DB::table('fee_groups_feetype')->where('id',$line)->update(['fine_type'=>'fix','fine_amount'=>'5.00']);
        $master = $this->postJson('/api/finance/assignments',['student_session_id'=>$enrollment,
            'fee_session_group_id'=>DB::table('fee_session_groups')->where('fee_groups_id',$group)->value('id'),'_session'=>22])->assertCreated()->json('id');
        Storage::fake('local');
        Storage::disk('local')->put('offline-payments/proof.pdf', "%PDF-1.4\n% synthetic receipt\n");
        $paymentDate = today()->subDays(2)->toDateString();
        $fields = ['student_session_id'=>$enrollment,'student_fees_master_id'=>$master,'fee_groups_feetype_id'=>$line,
            'payment_date'=>$paymentDate,'bank_from'=>'Bank transfer','bank_account_transferred'=>'Synthetic account',
            'reference'=>'TEST-REFERENCE','amount'=>'40.00','submit_date'=>now()->toDateTimeString(),'is_active'=>'0',
            'attachment'=>'offline-payments/proof.pdf'];
        $id = DB::table('offline_fees_payments')->insertGetId($fields);
        $duplicate = DB::table('offline_fees_payments')->insertGetId($fields);
        $reject = DB::table('offline_fees_payments')->insertGetId(['reference'=>'REJECT','attachment'=>'../private.pdf']+$fields);
        $wrong = DB::table('offline_fees_payments')->insertGetId(['student_session_id'=>$otherEnrollment,'reference'=>'WRONG']+$fields);

        $this->getJson($url.'?q=OFF-1&status=pending')->assertOk()->assertJsonPath('records.total',3)->assertJsonPath('counts.pending',4);
        $this->getJson($url.'?from=9999-01-01&to=2020-01-01')->assertUnprocessable();
        $quote = $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('quote.amount','35.00')
            ->assertJsonPath('quote.fine','5.00')->assertJsonPath('quote.outstanding','100.00')
            ->assertJsonPath('proof_available',true)->assertJsonPath('mobile','9000000000')->assertJsonPath('email','offline-test@example.invalid')->json('quote');
        $this->get($url.'/'.$id.'/proof')->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $this->get($url.'/'.$reject.'/proof')->assertNotFound();
        $this->getJson($url.'/'.$wrong)->assertOk()->assertJsonPath('quote',null);
        $approve = ['session'=>22,'decision'=>'approved','confirmed'=>true,'revision'=>$quote['revision'],'amount'=>'35.00','fine'=>'5.00'];
        $this->patchJson($url.'/'.$id,['confirmed'=>false]+$approve)->assertUnprocessable();
        $this->patchJson($url.'/'.$id,['amount'=>'39.00']+$approve)->assertUnprocessable();
        $this->patchJson($url.'/'.$wrong,$approve)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        // A manual receipt posted while review is open invalidates its quote.
        $this->postJson('/api/finance/collect',['session'=>22,'master'=>$master,'line'=>$line,'amount'=>'20.00','revision'=>0,'mode'=>'Cash','fine'=>'0'])->assertCreated();
        $this->patchJson($url.'/'.$id,$approve)->assertUnprocessable();
        $quote=$this->getJson($url.'/'.$id)->assertJsonPath('quote.outstanding','80.00')->json('quote');
        $approve['revision']=$quote['revision'];
        $receipt=$this->patchJson($url.'/'.$id,$approve)->assertOk()->json('receipt');
        $this->assertSame('1/2',$receipt);
        $this->assertDatabaseHas('offline_fees_payments',['id'=>$id,'is_active'=>'1','invoice_id'=>'1/2','amount'=>'40.00']);
        $entry=json_decode(DB::table('student_fees_deposite')->value('amount_detail'),true)[2];
        $this->assertSame('35.00',$entry['amount']);
        $this->assertSame('5.00',$entry['amount_fine']);
        $this->assertSame($paymentDate,$entry['date']);
        $this->assertSame($id,$entry['offline_request_id']);
        $this->patchJson($url.'/'.$id,$approve)->assertUnprocessable();
        $this->patchJson($url.'/'.$duplicate,['revision'=>2,'reply'=>'Review']+$approve)->assertUnprocessable();
        $this->patchJson($url.'/'.$reject,['session'=>22,'decision'=>'rejected','confirmed'=>true])->assertUnprocessable();
        $this->patchJson($url.'/'.$reject,['session'=>22,'decision'=>'rejected','confirmed'=>true,'reply'=>'Unverified transfer'])->assertOk();
        $this->assertDatabaseHas('offline_fees_payments',['id'=>$reject,'is_active'=>'2','invoice_id'=>null]);
        $this->assertDatabaseCount('student_fees_deposite',1);

        // Original transport request uses a separate charge ID, but the same
        // receipt table and totals; it must not appear as a regular Collect action.
        $route = DB::table('transport_route')->insertGetId(['route_title'=>'North route']);
        $pickup = DB::table('pickup_point')->insertGetId(['name'=>'Station']);
        $rp = DB::table('route_pickup_point')->insertGetId(['session_id'=>22,'transport_route_id'=>$route,'pickup_point_id'=>$pickup,'fees'=>'60.00','order_number'=>1]);
        $month = DB::table('transport_feemaster')->insertGetId(['session_id'=>22,'month'=>'November','due_date'=>today()->subDays(12)->toDateString(),'fine_type'=>'percentage','fine_percentage'=>'10.00']);
        $transport = DB::table('student_transport_fees')->insertGetId(['student_session_id'=>$enrollment,'route_pickup_point_id'=>$rp,'transport_feemaster_id'=>$month]);
        $transportRequest = DB::table('offline_fees_payments')->insertGetId(['student_transport_fee_id'=>$transport,
            'student_fees_master_id'=>null,'fee_groups_feetype_id'=>null,'amount'=>'36.00','reference'=>'TRANSPORT']+$fields);
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','105.00');
        $q=$this->getJson($url.'/'.$transportRequest)->assertJsonPath('fee.category','Transport')->assertJsonPath('quote.fine','6.00')
            ->assertJsonPath('quote.amount','30.00')->json('quote');
        $this->patchJson($url.'/'.$transportRequest,['session'=>22,'decision'=>'approved','confirmed'=>true,'revision'=>$q['revision'],'amount'=>'30.00','fine'=>'6.00'])->assertOk()->assertJsonPath('receipt','2/1');
        $this->assertDatabaseHas('student_fees_deposite',['id'=>2,'student_transport_fee_id'=>$transport,'student_fees_master_id'=>null,'fee_groups_feetype_id'=>null]);
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','75.00');
        $this->getJson('/api/finance/collections')->assertJsonPath('totals.Received','96.00')->assertJsonPath('totals.Fines','11.00');
        $this->assertDatabaseCount('student_fees_deposite',2);
        $this->assertDatabaseCount('student_applied_discounts',0);


        // The distinct manual transport endpoint records an actual receipt in
        // the same transport ledger without misusing regular master/type IDs.
        $transportMeta = $this->getJson('/api/finance/collect')->assertOk()->assertJsonPath('rows.0._payment.transport',$transport)->json('rows.0._payment');
        $manual = ['session'=>22,'transport'=>$transport,'revision'=>$transportMeta['revision'],'amount'=>'20.00','fine'=>'2.00','mode'=>'Cash'];
        $this->postJson('/api/finance/collect/transport',['discount'=>1]+$manual)->assertUnprocessable();
        $this->postJson('/api/finance/collect/transport',['amount'=>'99.00']+$manual)->assertUnprocessable();
        $this->postJson('/api/finance/collect/transport',['session'=>999]+$manual)->assertUnprocessable();
        $this->postJson('/api/finance/collect/transport',$manual)->assertCreated()->assertJsonPath('receipt','2/2');
        $this->postJson('/api/finance/collect/transport',$manual)->assertUnprocessable();
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','55.00');
        $this->getJson('/api/finance/history')->assertJsonPath('totals.Received','118.00');
        $this->postJson('/api/finance/receipts/2/1/void',['session'=>22,'reason'=>'Offline receipt'])->assertUnprocessable();
        $this->postJson('/api/finance/receipts/2/2/void',['session'=>22,'reason'=>'Synthetic correction'])->assertOk();
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','75.00');
        $this->getJson('/api/finance/collections')->assertJsonPath('totals.Received','96.00');
        $this->assertDatabaseCount('student_fees_deposite',2);

        // Role without scoped offline access cannot list, view, download or mutate.
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($url)->assertForbidden();
        $this->getJson($url.'/'.$id)->assertForbidden();
        $this->get($url.'/'.$id.'/proof')->assertForbidden();
        $this->patchJson($url.'/'.$id,$approve)->assertForbidden();
    }
}
