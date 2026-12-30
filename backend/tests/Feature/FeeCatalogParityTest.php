<?php

namespace Tests\Feature;

use App\Services\FeePenalty;
use Illuminate\Support\Facades\DB;

class FeeCatalogParityTest extends SchoolTestCase
{
    public function test_fine_types_and_original_filtered_bulk_assignments_are_transactional(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Four']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        $student=$this->postJson('/api/students',['session_id'=>22,'class_section_id'=>1,'firstname'=>'Synthetic student','admission_no'=>'FEE-001','gender'=>'Female','rte'=>'Yes','father_name'=>'Synthetic parent'])->assertCreated()->json('id');
        $enrollment=DB::table('student_session')->where('student_id',$student)->value('id');
        $group=$this->postJson('/api/finance/groups',['name'=>'Tuition group'])->assertCreated()->json('id');
        $type=$this->postJson('/api/finance/types',['type'=>'Tuition','code'=>'T'])->assertCreated()->json('id');
        $body=['_session'=>22,'fee_groups_id'=>$group,'feetype_id'=>$type,'amount'=>'100.00','due_date'=>'2026-01-01'];
        $line=$this->postJson('/api/finance/structures',$body+['fine_type'=>'fix','fine_amount'=>'4.75'])->assertCreated()->json('id');
        $this->assertDatabaseHas('fee_groups_feetype',['id'=>$line,'fine_type'=>'fix','fine_amount'=>'4.75']);
        $this->patchJson('/api/finance/structures/'.$line,$body+['fine_type'=>'percentage','fine_percentage'=>'10.25'])->assertOk();
        $this->assertDatabaseHas('fee_groups_feetype',['id'=>$line,'fine_type'=>'percentage','fine_amount'=>'10.25']);
        $this->patchJson('/api/finance/structures/'.$line,$body+['fine_type'=>'cumulative','fine_per_day'=>1,'fine_tiers'=>[
            ['overdue_day'=>0,'fine_amount'=>'5.00'],['overdue_day'=>2,'fine_amount'=>'10.00']
        ]])->assertOk();
        $this->getJson('/api/finance/structures')->assertOk()->assertJsonPath('rows.0.fine_type','cumulative')->assertJsonCount(2,'rows.0.fine_tiers');
        $row=DB::table('fee_groups_feetype')->where('id',$line)->first();
        $row->line=$line;
        $this->assertSame(2500,FeePenalty::suggested($row,[['amount_fine'=>'5.00']],'2026-01-05'));
        $this->patchJson('/api/finance/structures/'.$line,$body+['fine_type'=>'cumulative','fine_tiers'=>[
            ['overdue_day'=>0,'fine_amount'=>'5'],['overdue_day'=>0,'fine_amount'=>'10']
        ]])->assertUnprocessable();
        $this->assertDatabaseCount('cumulative_fine',2);
        $sessionGroup=$row->fee_session_group_id;
        $path='/api/finance/catalog/assign/groups/'.$sessionGroup;
        $search=$this->getJson($path.'?class_id=1&gender=Female&rte=Yes')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.assigned',false)->assertJsonPath('rows.0.father_name','Synthetic parent')->assertJsonPath('details.0.code','T')->assertJsonPath('details.0.type','Tuition');
        $this->getJson($path.'?gender=Male')->assertJsonPath('total',0);
        $change=['session_id'=>22,'changes'=>[['enrollment'=>$enrollment,'assigned'=>true,'revision'=>$search->json('rows.0.revision')]]];
        $this->patchJson($path,$change)->assertOk()->assertJsonPath('added',1);
        $this->patchJson($path,$change)->assertUnprocessable();
        $master=DB::table('student_fees_master')->where('student_session_id',$enrollment)->value('id');
        $this->assertDatabaseHas('student_fees_master',['id'=>$master,'fee_session_group_id'=>$sessionGroup]);
        $discount=$this->postJson('/api/finance/discounts',['_session'=>22,'name'=>'Merit','code'=>'M001','type'=>'fix','amount'=>'5.00','discount_limit'=>1,'expire_date'=>today()->addDays(10)->toDateString(),'description'=>'Test description'])->assertCreated()->json('id');
        $this->getJson('/api/finance/discounts')->assertJsonPath('rows.0.description','Test description');
        $discountPath='/api/finance/catalog/assign/discounts/'.$discount;
        $searchDiscount=$this->getJson($discountPath)->assertOk()->assertJsonPath('details.0.code','M001');
        $this->patchJson($discountPath,['session_id'=>22,'changes'=>[['enrollment'=>$enrollment,'assigned'=>true,'revision'=>$searchDiscount->json('rows.0.revision')]]])->assertOk()->assertJsonPath('added',1);
        $this->assertDatabaseHas('student_fees_discounts',['student_session_id'=>$enrollment,'fees_discount_id'=>$discount]);
        $assignedDiscount=DB::table('student_fees_discounts')->where('student_session_id',$enrollment)->value('id');
        $this->postJson('/api/finance/collect',['master'=>$master,'line'=>$line,'mode'=>'Cash','session'=>22,'amount'=>'10.00','fine'=>'0.00','revision'=>0,'discount'=>$assignedDiscount])->assertCreated();
        $this->getJson('/api/finance-collection/students/'.$enrollment.'?session=22')->assertOk()->assertJsonPath('applied_discounts.0.code','M001')->assertJsonPath('applied_discounts.0.name','Merit');
        $locked=$this->getJson($path)->assertJsonPath('rows.0.locked',true);
        $this->patchJson($path,['session_id'=>22,'changes'=>[['enrollment'=>$enrollment,'assigned'=>false,'revision'=>$locked->json('rows.0.revision')]]])->assertUnprocessable();
        $this->assertDatabaseHas('student_fees_master',['id'=>$master]);
        $this->patchJson('/api/finance/structures/'.$line,$body+['fine_type'=>'none'])->assertUnprocessable();
        $this->assertDatabaseCount('cumulative_fine',2);
    }
}
