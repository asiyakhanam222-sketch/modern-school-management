<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\{DB,Http,Mail};

class FeeWorkspaceReferenceTest extends SchoolTestCase
{
    private function ref(string $kind,int $id):string
    {
        return $this->postJson('/api/fee-workspace/references',['references'=>[['kind'=>$kind,'id'=>$id]]])->assertOk()->json('references.0.ref');
    }
    public function test_fee_search_refs_preserve_scoped_catalog_and_ledger_workflows():void
    {
        $p='/api/fee-workspace/';
        $this->getJson($p.'students')->assertUnauthorized();
        Http::fake();Mail::fake();$this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        $student=$this->postJson('/api/students',['session_id'=>22,'class_section_id'=>1,'firstname'=>'Synthetic','admission_no'=>'FEE-REF-QA'])->assertCreated()->json('id');
        $enrollment=DB::table('student_session')->where('student_id',$student)->value('id');
        $pair=$this->ref('pair',1);$class=$this->ref('class',1);$session=$this->ref('session',22);
        $this->getJson($p.'students?pair=1')->assertNotFound();
        $ref=$this->getJson($p.'students?'.http_build_query(['pair_ref'=>$pair,'class_id_ref'=>$class]))->assertOk()->assertJsonPath('total',1)->json('rows.0.enrollment_ref');
        $this->assertSame($ref,$this->ref('enrollment',$enrollment));
        $this->getJson($p.'student?ref='.$ref.'&session_ref='.$session)->assertOk()->assertJsonPath('student.admission_no','FEE-REF-QA');
        $this->getJson($p.'student?ref='.$pair.'&session_ref='.$session)->assertNotFound();
        $this->getJson($p.'student?ref='.$enrollment.'&session_ref='.$session)->assertNotFound();
        $this->getJson($p.'student?ref='.$ref.'&session=22')->assertNotFound();
        foreach(['groups','types','structures','discounts'] as $kind)$this->getJson($p.'catalog?kind='.$kind)->assertOk();
        $group=$this->postJson($p.'catalog?kind=groups',['name'=>'Synthetic fees'])->assertCreated()->json('id');
        $type=$this->postJson($p.'catalog?kind=types',['type'=>'Synthetic tuition','code'=>'REF-T'])->assertCreated()->json('id');
        $groupRef=$this->ref('groups',$group);$typeRef=$this->ref('types',$type);
        $this->patchJson($p.'catalog?kind=groups&ref='.$groupRef,['name'=>'Synthetic fees updated'])->assertOk();
        $this->patchJson($p.'catalog?kind=groups&ref='.$typeRef,['name'=>'Wrong kind'])->assertNotFound();
        $line=$this->postJson($p.'catalog?kind=structures',['_session'=>22,'fee_groups_id'=>$group,'feetype_id'=>$type,'amount'=>'100.00','due_date'=>today()->toDateString(),'fine_type'=>'none'])->assertCreated()->json('id');
        $sg=DB::table('fee_groups_feetype')->where('id',$line)->value('fee_session_group_id');
        $groupAssignment=$this->ref('assignment-group',$sg);$assign=$p.'assignment?kind=groups&ref='.$groupAssignment;
        $row=$this->getJson($assign.'&pair_ref='.$pair)->assertOk()->assertJsonPath('total',1)->json('rows.0');
        $this->patchJson($assign,['session_id'=>22,'changes'=>[['enrollment'=>$enrollment,'assigned'=>true,'revision'=>$row['revision']]]])->assertOk()->assertJsonPath('added',1);
        $master=DB::table('student_fees_master')->where('student_session_id',$enrollment)->value('id');
        $this->getJson($p.'due-options')->assertOk();
        $due=$this->postJson($p.'due-search',['session_id'=>22,'all_fees'=>true,'fee_keys'=>[]])->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.enrollment_ref',$ref);
        $this->assertSame('100.00',$due->json('rows.0.balance'));
        $this->postJson($p.'export?format=pdf',['session_id'=>22,'all_fees'=>true,'fee_keys'=>[]])->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($p.'processing?ref='.$ref.'&session_ref='.$session)->assertOk();
        $this->getJson($p.'adjustments?ref='.$ref.'&session_ref='.$session)->assertOk();
        $result=$this->postJson($p.'student?ref='.$ref,['session'=>22,'date'=>today()->toDateString(),'mode'=>'Cash','description'=>'Synthetic test only','payments'=>[['master'=>$master,'line'=>$line,'revision'=>0,'amount'=>'10.00','fine'=>'0.00','discount'=>null]]])->assertCreated()->json('receipts.0');
        [$deposit,$invoice]=array_map('intval',explode('/',$result));
        $this->getJson($p.'receipts?pair_ref='.$pair.'&payment_id='.$result)->assertOk()->assertJsonPath('total',1);
        $dep=$this->ref('deposit',$deposit);$inv=$this->ref('invoice',$invoice);
        $this->postJson($p.'receipt-void?deposit_ref='.$dep.'&invoice_ref='.$inv,['session'=>22,'reason'=>'Synthetic test reversal'])->assertOk();
        $this->getJson($p.'offline?pair_ref='.$pair)->assertOk();
        $this->getJson($p.'carry?pair_ref='.$pair)->assertOk();
        $this->getJson($p.'reminders')->assertOk();
        $this->postJson($p.'reminder-initialize')->assertOk();
        $this->getJson($p.'reminder-preview?as_of='.today()->toDateString())->assertOk();
        $this->getJson($p.'reminder-automation')->assertOk();
        $this->postJson($p.'references',['references'=>[['kind'=>'enrollment','id'=>99999]]])->assertNotFound();
        $this->postJson($p.'references',['references'=>[['kind'=>'invented','id'=>1]]])->assertNotFound();
        Mail::assertNothingSent();Http::assertNothingSent();
    }
}
