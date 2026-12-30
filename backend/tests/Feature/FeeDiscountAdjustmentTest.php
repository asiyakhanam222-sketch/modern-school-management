<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FeeDiscountAdjustmentTest extends SchoolTestCase
{
    public function test_standalone_discount_adjustment_preserves_received_amount_and_retains_audit(): void
    {
        $this->getJson('/api/finance/discount-adjustments/1?session=22')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>100,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>100,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>100,'class_id'=>100,'section_id'=>100]);
        $student=$this->postJson('/api/students',['session_id'=>22,'class_section_id'=>100,'firstname'=>'Synthetic','admission_no'=>'DIS-1'])->assertCreated()->json('id');
        $other=$this->postJson('/api/students',['session_id'=>22,'class_section_id'=>100,'firstname'=>'Other','admission_no'=>'DIS-2'])->assertCreated()->json('id');
        $enrollment=(int)DB::table('student_session')->where('student_id',$student)->value('id');
        $otherEnrollment=(int)DB::table('student_session')->where('student_id',$other)->value('id');
        DB::table('fee_groups')->insert(['id'=>100,'name'=>'Tuition group']);
        DB::table('feetype')->insert(['id'=>100,'type'=>'Tuition','code'=>'TUI']);
        DB::table('fee_groups_feetype')->insert(['id'=>100,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>100,'session_id'=>22,'amount'=>'100.00','due_date'=>today()->toDateString()]);
        DB::table('student_fees_master')->insert(['id'=>100,'student_session_id'=>$enrollment,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0]);
        $discounts=[
            [1,'Collection','FIX5','fix','5.00',null,today()->addDay(),$enrollment,'assigned',null],
            [2,'Standalone','FIX15','fix','15.00',null,today()->addDay(),$enrollment,'assigned',null],
            [3,'Percent','P50','percentage',null,'50.00',today()->addDay(),$enrollment,'assigned',null],
            [4,'Large','LARGE','fix','250.00',null,today()->addDay(),$enrollment,'assigned',null],
            [5,'Expired','EXPIRED','fix','4.00',null,today()->subDay(),$enrollment,'assigned',null],
            [6,'Other','OTHER','fix','5.00',null,today()->addDay(),$otherEnrollment,'assigned',null],
            [7,'Legacy','LEGACY','fix','5.00',null,today()->addDay(),$enrollment,'applied','400/1'],
        ];
        foreach($discounts as [$id,$name,$code,$type,$amount,$percentage,$expiry,$owner,$status,$paymentId]){
            DB::table('fees_discounts')->insert(['id'=>$id,'session_id'=>22,'name'=>$name,'code'=>$code,'type'=>$type,
                'amount'=>$amount,'percentage'=>$percentage,'discount_limit'=>1,'expire_date'=>$expiry->toDateString()]);
            DB::table('student_fees_discounts')->insert(['id'=>$id,'student_session_id'=>$owner,'fees_discount_id'=>$id,'status'=>$status,'payment_id'=>$paymentId]);
        }

        $collect='/api/finance/collect';
        $initial=['session'=>22,'master'=>100,'line'=>100,'revision'=>0,'amount'=>'20.00','fine'=>'3.00','discount'=>1,'mode'=>'Cash'];
        $receipt=$this->postJson($collect,$initial)->assertCreated()->json('receipt');
        [$deposit,$invoice]=array_map('intval',explode('/',$receipt));
        $route='/api/finance/discount-adjustments/'.$enrollment;
        $apply=$route.'/'.$receipt.'/apply';$reverse=$route.'/'.$receipt.'/reverse';
        $open=$this->getJson($route.'?session=22')->assertOk()->assertJsonPath('receipts.0.receipt',$receipt)
            ->assertJsonPath('receipts.0.discount','5.00')->assertJsonPath('receipts.0.outstanding','75.00')
            ->assertJsonPath('receipts.0.applied.0.kind','collection')->assertJsonCount(3,'receipts.0.offers');
        $old=$open->json('receipts.0.applied.0.id');
        $amountInput=['session'=>22,'revision'=>1,'confirmed'=>true,'reason'=>'Synthetic adjustment','assignment'=>2,'amount'=>'15.00'];
        $this->getJson($route.'?session=21')->assertConflict();
        $this->postJson('/api/finance/discount-adjustments/'.$otherEnrollment.'/'.$receipt.'/apply',$amountInput)->assertNotFound();
        $this->postJson($apply,['confirmed'=>false]+$amountInput)->assertUnprocessable();
        $this->postJson($apply,['assignment'=>6]+$amountInput)->assertUnprocessable();
        $this->postJson($apply,['assignment'=>5]+$amountInput)->assertUnprocessable();
        $this->postJson($apply,['assignment'=>7]+$amountInput)->assertUnprocessable();
        $this->postJson($apply,['amount'=>'15.01']+$amountInput)->assertUnprocessable();
        $this->assertDatabaseCount('student_applied_discounts',1);
        DB::table('student_fees_discounts')->insert(['id'=>88,'student_session_id'=>$enrollment,'fees_discount_id'=>2,'status'=>'assigned']);
        $this->postJson($apply,$amountInput)->assertUnprocessable();
        DB::table('student_fees_discounts')->where('id',88)->delete();
        DB::table('student_fees_deposite')->insert(['id'=>88,'student_fees_master_id'=>100,'fee_groups_feetype_id'=>100,
            'student_transport_fee_id'=>500,'amount_detail'=>'{}']);
        $this->getJson($route.'?session=22')->assertOk()->assertJsonPath('receipts.0.blocked','Duplicate fee deposits or assignments require reconciliation.');
        $this->postJson($apply,$amountInput)->assertUnprocessable();
        DB::table('student_fees_deposite')->where('id',88)->delete();
        $this->postJson($apply,$amountInput)->assertCreated()->assertJsonPath('revision',2);
        $this->postJson($apply,$amountInput)->assertUnprocessable(); // Replay is stale; never double counts.
        $this->postJson($apply,['revision'=>2]+$amountInput)->assertUnprocessable(); // Duplicate use on same receipt.
        $this->postJson($collect,['revision'=>1,'discount'=>null,'amount'=>'1.00']+$initial)->assertUnprocessable(); // stale collection quote
        $entries=json_decode(DB::table('student_fees_deposite')->where('id',$deposit)->value('amount_detail'),true);
        $this->assertSame('20.00',$entries[$invoice]['amount']);
        $this->assertSame('3.00',$entries[$invoice]['amount_fine']);
        $this->assertSame('20.00',$entries[$invoice]['amount_discount']);

        $this->postJson($apply,['revision'=>2,'assignment'=>3,'amount'=>'50.00']+$amountInput)->assertCreated()->assertJsonPath('revision',3);
        $this->postJson($apply,['revision'=>3,'assignment'=>4,'amount'=>'250.00']+$amountInput)->assertUnprocessable();
        $this->postJson($apply,['revision'=>3,'assignment'=>4,'amount'=>'10.00']+$amountInput)->assertCreated()->assertJsonPath('revision',4);
        $detail='/api/finance-collection/students/'.$enrollment.'?session=22';
        $this->getJson($detail)->assertOk()->assertJsonPath('totals.Outstanding','0.00')->assertJsonPath('totals.Received','23.00')
            ->assertJsonPath('totals.Discounts','80.00')->assertJsonCount(4,'applied_discounts');
        $this->assertDatabaseCount('student_applied_discounts',4);
        $now=$this->getJson($route.'?session=22')->assertOk()->assertJsonPath('receipts.0.outstanding','0.00')
            ->assertJsonCount(4,'receipts.0.applied')->assertJsonCount(3,'receipts.0.history');
        $new=collect($now->json('receipts.0.applied'))->firstWhere('code','FIX15')['id'];
        $revert=['session'=>22,'reason'=>'Synthetic reversal','confirmed'=>true,'revision'=>4,'application'=>$new,'amount'=>'15.00'];
        DB::table('student_fees_processing')->insert(['gateway_ins_id'=>7,'fee_category'=>'fees','student_fees_master_id'=>100,'fee_groups_feetype_id'=>100]);
        $this->getJson($route.'?session=22')->assertOk()->assertJsonPath('receipts.0.blocked','An online processing attempt is unresolved for this fee. Reconcile it before adjusting discounts.');
        $this->postJson($reverse,$revert)->assertUnprocessable();
        DB::table('student_fees_processing')->where('student_fees_master_id',100)->delete();
        $this->postJson($reverse,['amount'=>'14.99']+$revert)->assertUnprocessable();
        $this->postJson($reverse,$revert)->assertOk()->assertJsonPath('revision',5);
        $this->postJson($reverse,$revert)->assertUnprocessable();
        $this->postJson($reverse,['revision'=>5,'application'=>$old,'amount'=>'5.00']+$revert)->assertOk()->assertJsonPath('revision',6);
        $this->getJson($detail)->assertOk()->assertJsonPath('totals.Outstanding','20.00')->assertJsonPath('totals.Received','23.00')
            ->assertJsonPath('totals.Discounts','60.00')->assertJsonCount(2,'applied_discounts');
        $this->assertDatabaseCount('student_applied_discounts',2);
        $this->getJson($route.'?session=22')->assertOk()->assertJsonCount(5,'receipts.0.history');
        $entries=json_decode(DB::table('student_fees_deposite')->where('id',$deposit)->value('amount_detail'),true);
        $this->assertSame('20.00',$entries[$invoice]['amount']);
        $this->assertSame('3.00',$entries[$invoice]['amount_fine']);

        $this->postJson('/api/finance/receipts/'.$receipt.'/void',['session'=>22,'reason'=>'Synthetic void'])->assertOk();
        $entries=json_decode(DB::table('student_fees_deposite')->where('id',$deposit)->value('amount_detail'),true);
        $this->assertCount(5,$entries[$invoice]['original']['discount_events']);
        $this->assertSame('20.00',$entries[$invoice]['original']['amount']);
        $this->assertSame('3.00',$entries[$invoice]['original']['amount_fine']);
        $this->assertDatabaseCount('student_applied_discounts',0);

        // A previously valid historical receipt without the modern office marker is read-only.
        $historical=['amount'=>'10.00','amount_discount'=>'3.00','amount_fine'=>'1.00','date'=>today()->toDateString(),'payment_mode'=>'bank_payment'];
        $entries[2]=$historical;
        DB::table('student_fees_deposite')->where('id',$deposit)->update(['amount_detail'=>json_encode((object)$entries)]);
        $this->postJson($route.'/'.$deposit.'/2/apply',['revision'=>8]+$amountInput)->assertUnprocessable();
        $this->getJson($route.'?session=22')->assertOk()->assertJsonPath('receipts.1.blocked','Only active regular office receipts may be adjusted. Historical/external payments are protected.');

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($route.'?session=22')->assertForbidden();
    }
}
