<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class DueFeeSearchTest extends SchoolTestCase
{
    public function test_search_uses_scoped_regular_and_transport_due_balances_and_filtered_exports(): void
    {
        $this->getJson('/api/finance/due-search/options')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id'=>1,'class'=>'Four'],['id'=>2,'class'=>'Five']]);
        DB::table('sections')->insert([['id'=>1,'section'=>'A'],['id'=>2,'section'=>'B']]);
        DB::table('class_sections')->insert([['id'=>1,'class_id'=>1,'section_id'=>1],['id'=>2,'class_id'=>2,'section_id'=>2]]);
        $student = function ($name,$admission,$pair) {
            return $this->postJson('/api/students',['session_id'=>22,'firstname'=>$name,'admission_no'=>$admission,'class_section_id'=>$pair])->assertCreated()->json('id');
        };
        $a=$student('Alice','DF-01',1);
        $b=$student('Ben','DF-02',2);
        $c=$student('Carol','DF-03',1);
        $enroll = fn($id)=>DB::table('student_session')->where('student_id',$id)->value('id');
        $ea=$enroll($a);$eb=$enroll($b);$ec=$enroll($c);
        DB::table('fee_groups')->insert([['id'=>1,'name'=>'Term','is_system'=>0,'nature'=>'regular'],['id'=>2,'name'=>'Custom','is_system'=>1,'nature'=>'custom']]);
        DB::table('feetype')->insert([['id'=>1,'type'=>'Tuition','code'=>'T','nature'=>'regular'],['id'=>2,'type'=>'Lab','code'=>'L','nature'=>'regular'],['id'=>3,'type'=>'Special','code'=>'S','nature'=>'custom']]);
        DB::table('fee_session_groups')->insert([['id'=>1,'fee_groups_id'=>1,'session_id'=>22],['id'=>2,'fee_groups_id'=>2,'session_id'=>22]]);
        DB::table('fee_groups_feetype')->insert([
            ['id'=>1,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'100.55','due_date'=>'2026-04-01'],
            ['id'=>2,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>2,'session_id'=>22,'amount'=>'50.00','due_date'=>'2026-05-01'],
            ['id'=>3,'fee_session_group_id'=>2,'fee_groups_id'=>2,'feetype_id'=>3,'session_id'=>22,'amount'=>'900.00','due_date'=>'2026-04-01'],
            ['id'=>4,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>99,'amount'=>'400.00','due_date'=>'2026-04-01'],
        ]);
        DB::table('student_fees_master')->insert([
            ['id'=>1,'student_session_id'=>$ea,'fee_session_group_id'=>1,'is_system'=>0,'amount'=>'0.00'],
            ['id'=>2,'student_session_id'=>$eb,'fee_session_group_id'=>1,'is_system'=>0,'amount'=>'0.00'],
            ['id'=>3,'student_session_id'=>$ec,'fee_session_group_id'=>1,'is_system'=>0,'amount'=>'0.00'],
            ['id'=>4,'student_session_id'=>$ea,'fee_session_group_id'=>2,'is_system'=>1,'amount'=>'25.00'],
        ]);
        // The original deposit JSON stores receipt principal, applied discounts,
        // and already received fine separately. Fine is never deducted from due principal.
        $entry=fn($amount,$discount='0.00',$fine='0.00')=>json_encode((object)[1=>['amount'=>$amount,'amount_discount'=>$discount,'amount_fine'=>$fine,'date'=>'2026-04-02']]);
        DB::table('student_fees_deposite')->insert([
            ['id'=>1,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>1,'student_transport_fee_id'=>null,'amount_detail'=>$entry('30.01','10.06','2.20')],
            ['id'=>2,'student_fees_master_id'=>2,'fee_groups_feetype_id'=>1,'student_transport_fee_id'=>null,'amount_detail'=>$entry('100.55')],
        ]);
        DB::table('students')->where('id',$c)->update(['is_active'=>'no']);
        DB::table('route_pickup_point')->insert(['id'=>1,'session_id'=>22,'transport_route_id'=>1,'pickup_point_id'=>1,'fees'=>'80.00','order_number'=>1]);
        DB::table('transport_feemaster')->insert([['id'=>1,'session_id'=>22,'month'=>'April','due_date'=>'2026-04-10'],['id'=>2,'session_id'=>99,'month'=>'May','due_date'=>'2026-05-10']]);
        DB::table('student_transport_fees')->insert(['id'=>1,'transport_feemaster_id'=>1,'student_session_id'=>$ea,'route_pickup_point_id'=>1]);
        DB::table('student_fees_deposite')->insert(['id'=>3,'student_transport_fee_id'=>1,'amount_detail'=>$entry('10.00','0.00','1.50')]);
        $url='/api/finance/due-search';
        $options=$this->getJson($url.'/options')->assertOk()->assertJsonCount(3,'fee_groups')->assertJsonPath('can_collect',true)->json('fee_groups');
        $keys=collect($options)->flatMap(fn($group)=>$group['lines'])->pluck('key')->all();
        $this->assertContains('transport:1',$keys);
        $this->assertNotContains('regular:4',$keys);
        $this->assertNotContains('transport:2',$keys);
        $base=['session_id'=>22,'all_fees'=>false,'fee_keys'=>['regular:1','transport:1','regular:3']];
        $this->postJson($url,$base)->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.enrollment_id',$ea)
            ->assertJsonPath('rows.0.charge','205.55')->assertJsonPath('rows.0.paid','40.01')
            ->assertJsonPath('rows.0.discount','10.06')->assertJsonPath('rows.0.fine','3.70')->assertJsonPath('rows.0.balance','155.48')
            ->assertJsonPath('totals.balance','155.48')->assertJsonCount(3,'rows.0.fees');
        $this->postJson($url,['all_fees'=>true,'fee_keys'=>[]]+$base)->assertOk()->assertJsonPath('total',2)->assertJsonPath('totals.balance','255.48');
        $this->postJson($url,['class_id'=>1,'section_id'=>1,'keyword'=>'DF-01','due_from'=>'2026-04-09','due_to'=>'2026-04-11']+$base)
            ->assertOk()->assertJsonPath('total',1)->assertJsonPath('totals.balance','70.00')->assertJsonCount(1,'rows.0.fees');
        $this->postJson($url,['class_id'=>2,'section_id'=>2]+$base)->assertOk()->assertJsonPath('total',0);
        $this->postJson($url,['keyword'=>'Carol']+$base)->assertOk()->assertJsonPath('total',0);
        $this->postJson($url,['fee_keys'=>['regular:4']]+$base)->assertUnprocessable();
        $this->postJson($url,['fee_keys'=>['transport:2']]+$base)->assertUnprocessable();
        $this->postJson($url,['fee_keys'=>[]]+$base)->assertUnprocessable();
        $this->postJson($url,['class_id'=>1,'section_id'=>2]+$base)->assertUnprocessable();
        $this->postJson($url,['due_from'=>'2026-05-02','due_to'=>'2026-04-01']+$base)->assertUnprocessable();
        $this->postJson($url,['session_id'=>99]+$base)->assertConflict();
        $pdf=$this->postJson($url.'/export/pdf',['fee_keys'=>['transport:1']]+$base)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF',$pdf->getContent());
        $xlsx=$this->postJson($url.'/export/xlsx',['fee_keys'=>['transport:1']]+$base)->assertOk();
        $this->assertStringStartsWith('PK',$xlsx->getContent());
        $this->postJson($url.'/export/pdf',['class_id'=>2,'section_id'=>2]+$base)->assertUnprocessable();
        DB::table('permission_group')->where('short_code','transport')->update(['is_active'=>0]);
        $this->postJson($url,['fee_keys'=>['transport:1']]+$base)->assertUnprocessable();
        DB::table('permission_group')->where('short_code','transport')->update(['is_active'=>1]);
        DB::table('student_fees_deposite')->insert(['id'=>4,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>1,'amount_detail'=>$entry('1.00')]);
        $this->postJson($url,$base)->assertUnprocessable();
        DB::table('student_fees_deposite')->where('id',4)->delete();
        $this->assertDatabaseCount('student_fees_deposite',3);

        // Teacher with scoped class permission can query their own due balances only.
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('sch_settings')->updateOrInsert(['id'=>1],['session_id'=>22,'class_teacher'=>'yes']);
        DB::table('class_teacher')->insert(['class_id'=>1,'section_id'=>1,'session_id'=>22,'staff_id'=>DB::table('staff')->value('id')]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $permission=DB::table('permission_category')->where('short_code','search_due_fees')->value('id');
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$permission],['can_view'=>1,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($url.'/options')->assertOk()->assertJsonCount(1,'pairs')->assertJsonPath('can_collect',false)->assertJsonPath('can_view_collection',false);
        $this->postJson($url,['all_fees'=>true,'fee_keys'=>[]]+$base)->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.enrollment_id',$ea);
        $this->postJson($url,['class_id'=>2,'section_id'=>2]+$base)->assertUnprocessable();
        DB::table('roles_permissions')->where('role_id',2)->where('perm_cat_id',$permission)->update(['can_view'=>0]);
        $this->getJson($url.'/options')->assertForbidden();
        $this->postJson($url,$base)->assertForbidden();
        $this->postJson($url.'/export/pdf',$base)->assertForbidden();
    }
}
