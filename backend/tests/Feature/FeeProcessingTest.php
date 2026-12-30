<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class FeeProcessingTest extends SchoolTestCase
{
    public function test_pending_gateway_fees_display_and_block_duplicate_receipts_without_mutating_provider_or_ledger(): void
    {
        $base='/api/finance-collection/students/';
        $this->getJson($base.'1/processing?session=22')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id'=>100,'class'=>'Five'],['id'=>101,'class'=>'Six']]);
        DB::table('sections')->insert([['id'=>100,'section'=>'A'],['id'=>101,'section'=>'B']]);
        DB::table('class_sections')->insert([['id'=>100,'class_id'=>100,'section_id'=>100],['id'=>101,'class_id'=>101,'section_id'=>101]]);
        $a=$this->postJson('/api/students',['session_id'=>22,'firstname'=>'Pending','admission_no'=>'PROC-1','class_section_id'=>100])->assertCreated()->json('id');
        $b=$this->postJson('/api/students',['session_id'=>22,'firstname'=>'Other','admission_no'=>'PROC-2','class_section_id'=>101])->assertCreated()->json('id');
        $ea=DB::table('student_session')->where('student_id',$a)->value('id');
        $eb=DB::table('student_session')->where('student_id',$b)->value('id');
        $group=DB::table('fee_groups')->insertGetId(['name'=>'School fees']);
        $type=DB::table('feetype')->insertGetId(['type'=>'Tuition','code'=>'TUI']);
        $line=DB::table('fee_groups_feetype')->insertGetId(['fee_session_group_id'=>100,'fee_groups_id'=>$group,'feetype_id'=>$type,
            'session_id'=>22,'amount'=>'100.00','due_date'=>today()->toDateString()]);
        DB::table('student_fees_master')->insert([['id'=>100,'student_session_id'=>$ea,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0],
            ['id'=>101,'student_session_id'=>$eb,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0]]);
        DB::table('route_pickup_point')->insert(['id'=>100,'session_id'=>22,'fees'=>'40.00']);
        DB::table('transport_feemaster')->insert(['id'=>100,'session_id'=>22,'month'=>'January','due_date'=>today()->addDay()->toDateString(),'fine_type'=>'none']);
        DB::table('student_transport_fees')->insert(['id'=>100,'student_session_id'=>$ea,'transport_feemaster_id'=>100,'route_pickup_point_id'=>100]);

        // A real existing receipt should never be replaced or double-counted.
        $payment=['session'=>22,'master'=>100,'line'=>$line,'revision'=>0,'amount'=>'20.00','fine'=>'1.00','mode'=>'Cash'];
        $receipt=$this->postJson('/api/finance/collect',$payment)->assertCreated()->json('receipt');
        $original=DB::table('student_fees_deposite')->value('amount_detail');
        $details=['amount'=>'30.00','amount_discount'=>'5.00','amount_fine'=>'2.00','date'=>today()->toDateString(),
            'description'=>'Synthetic online request','payment_mode'=>'Payfast'];
        $gateway=['gateway_name'=>'payfast','module_type'=>'fees','parameter_details'=>'SYNTHETIC-PARAMETERS-DO-NOT-EXPOSE',
            'payment_status'=>'processing'];
        DB::table('gateway_ins')->insert([
            ['id'=>100,'unique_id'=>'GATE-1']+$gateway,
            ['id'=>101,'unique_id'=>'GATE-2','payment_status'=>'success']+$gateway,
            ['id'=>102,'unique_id'=>'GATE-3']+$gateway,
            ['id'=>103,'unique_id'=>'OTHER-STUDENT-GATE']+$gateway,
        ]);
        DB::table('student_fees_processing')->insert([
            ['id'=>100,'gateway_ins_id'=>100,'fee_category'=>'fees','student_fees_master_id'=>100,'fee_groups_feetype_id'=>$line,'student_transport_fee_id'=>null,'amount_detail'=>json_encode($details)],
            ['id'=>101,'gateway_ins_id'=>101,'fee_category'=>'fees','student_fees_master_id'=>100,'fee_groups_feetype_id'=>$line,'student_transport_fee_id'=>null,'amount_detail'=>json_encode($details)],
            ['id'=>102,'gateway_ins_id'=>102,'fee_category'=>'transport','student_fees_master_id'=>null,'fee_groups_feetype_id'=>null,'student_transport_fee_id'=>100,'amount_detail'=>json_encode(['amount'=>'10.00','amount_discount'=>'0.00','amount_fine'=>'1.00']+$details)],
            ['id'=>103,'gateway_ins_id'=>103,'fee_category'=>'fees','student_fees_master_id'=>101,'fee_groups_feetype_id'=>$line,'student_transport_fee_id'=>null,'amount_detail'=>json_encode($details)],
        ]);

        $path=$base.$ea.'/processing?session=22';
        $res=$this->getJson($path)->assertOk()->assertJsonPath('total',3)->assertJsonCount(3,'rows')
            ->assertJsonPath('student.admission_no','PROC-1')->assertJsonPath('rows.0.group','School fees')
            ->assertJsonPath('rows.0.code','TUI')->assertJsonPath('rows.0.payment_id','GATE-1')
            ->assertJsonPath('rows.0.pending_principal','30.00')->assertJsonPath('rows.0.pending_discount','5.00')
            ->assertJsonPath('rows.0.pending_fine','2.00')->assertJsonPath('rows.0.mode','Payfast')
            ->assertJsonPath('rows.0.confirmed_paid','20.00')->assertJsonPath('rows.0.balance','80.00')
            ->assertJsonPath('rows.1.status','Needs review')->assertJsonPath('rows.1.provider_status','success')
            ->assertJsonPath('rows.2.kind','transport')->assertJsonPath('rows.2.code','January')
            ->assertJsonPath('rows.2.pending_principal','10.00')->assertJsonPath('totals.Assigned charges','140.00')
            ->assertJsonPath('totals.Confirmed outstanding','120.00')->assertJsonPath('totals.Pending principal (requests)','70.00')
            ->assertJsonPath('reconciliation_available',false);
        $this->assertStringNotContainsString('SYNTHETIC-PARAMETERS-DO-NOT-EXPOSE',$res->getContent());
        $this->assertStringNotContainsString('OTHER-STUDENT-GATE',$res->getContent());
        $this->getJson($base.$ea.'/processing?session=999')->assertConflict();
        $this->getJson($base.'999999/processing?session=22')->assertNotFound();
        $this->getJson($base.$eb.'/processing?session=22')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.payment_id','OTHER-STUDENT-GATE');
        $this->getJson($base.$ea.'?session=22')->assertOk()->assertJsonPath('rows.0._processing',1)
            ->assertJsonPath('rows.0._payment',null)->assertJsonPath('rows.1._processing',1)->assertJsonPath('rows.1._payment',null)
            ->assertJsonPath('totals.Outstanding','120.00')->assertJsonPath('receipts.0._void',null);

        $this->postJson('/api/finance/collect',['revision'=>1,'amount'=>'10.00']+$payment)->assertUnprocessable();
        $this->postJson('/api/finance/collect/transport',['session'=>22,'transport'=>100,'revision'=>0,'amount'=>'10.00','fine'=>'0.00','mode'=>'Cash'])->assertUnprocessable();
        $batch=['session'=>22,'mode'=>'Cash','payments'=>[['master'=>100,'line'=>$line,'revision'=>1,'amount'=>'10.00','fine'=>'0.00'],
            ['transport'=>100,'revision'=>0,'amount'=>'10.00','fine'=>'0.00']]];
        $this->postJson($base.$ea.'/collect',$batch)->assertUnprocessable();
        $this->postJson('/api/finance/receipts/'.$receipt.'/void',['session'=>22,'reason'=>'Synthetic attempted reversal'])->assertUnprocessable();

        $offline=DB::table('offline_fees_payments')->insertGetId(['student_session_id'=>$ea,'student_fees_master_id'=>100,'fee_groups_feetype_id'=>$line,
            'payment_date'=>today()->toDateString(),'bank_from'=>'Bank','bank_account_transferred'=>'Test','reference'=>'SYNTHETIC','amount'=>'10.00',
            'submit_date'=>now()->toDateTimeString(),'is_active'=>'0']);
        $this->getJson('/api/finance/offline-payments/'.$offline)->assertOk()->assertJsonPath('quote',null);
        $this->patchJson('/api/finance/offline-payments/'.$offline,['session'=>22,'decision'=>'approved','confirmed'=>true,'revision'=>1,'amount'=>'10.00','fine'=>'0.00'])->assertUnprocessable();
        $this->assertDatabaseHas('offline_fees_payments',['id'=>$offline,'is_active'=>'0']);
        $this->assertSame($original,DB::table('student_fees_deposite')->value('amount_detail'));
        $this->assertDatabaseCount('student_fees_deposite',1);
        $this->assertDatabaseCount('student_fees_processing',4);

        // Restricted teacher can only inspect their assigned class, even with
        // Collect Fees view/add grants. Revoking add also hides details.
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('sch_settings')->updateOrInsert(['id'=>1],['session_id'=>22,'class_teacher'=>'yes']);
        DB::table('class_teacher')->insert(['class_id'=>100,'section_id'=>100,'session_id'=>22,'staff_id'=>DB::table('staff')->value('id')]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $permission=DB::table('permission_category')->where('short_code','collect_fees')->value('id');
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$permission],['can_view'=>1,'can_add'=>1,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($path)->assertOk()->assertJsonPath('total',3);
        $this->getJson($base.$eb.'/processing?session=22')->assertNotFound();
        DB::table('roles_permissions')->where('role_id',2)->where('perm_cat_id',$permission)->update(['can_add'=>0]);
        $this->getJson($path)->assertForbidden();
    }

    public function test_malformed_processing_row_is_visible_but_never_counted_as_payment(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>100,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>100,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>100,'class_id'=>100,'section_id'=>100]);
        $student=$this->postJson('/api/students',['session_id'=>22,'firstname'=>'Pending','admission_no'=>'PROC-BAD','class_section_id'=>100])->assertCreated()->json('id');
        $e=DB::table('student_session')->where('student_id',$student)->value('id');
        DB::table('fee_groups')->insert(['id'=>100,'name'=>'School fees']);
        DB::table('feetype')->insert(['id'=>100,'type'=>'Tuition']);
        DB::table('fee_groups_feetype')->insert(['id'=>100,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>100,
            'session_id'=>22,'amount'=>'50.00','due_date'=>today()->toDateString()]);
        DB::table('student_fees_master')->insert(['id'=>100,'student_session_id'=>$e,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0]);
        DB::table('gateway_ins')->insert(['id'=>100,'module_type'=>'fees','gateway_name'=>'payfast','unique_id'=>'SYNTHETIC','parameter_details'=>'SECRET-IN-JSON','payment_status'=>'processing']);
        DB::table('student_fees_processing')->insert(['id'=>100,'gateway_ins_id'=>100,'fee_category'=>'fees','student_fees_master_id'=>100,
            'fee_groups_feetype_id'=>100,'amount_detail'=>'{invalid']);
        $this->getJson('/api/finance-collection/students/'.$e.'/processing?session=22')->assertOk()->assertJsonPath('rows.0.status','Needs review')
            ->assertJsonPath('rows.0.pending_principal',null)->assertJsonPath('totals.Pending principal (requests)',null)
            ->assertJsonPath('rows.0.balance','50.00');
        $this->postJson('/api/finance/collect',['session'=>22,'master'=>100,'line'=>100,'revision'=>0,'amount'=>'10.00','fine'=>'0.00','mode'=>'Cash'])->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_deposite',0);
        $this->assertDatabaseCount('student_fees_processing',1);
    }
}
