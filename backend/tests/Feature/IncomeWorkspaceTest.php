<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class IncomeWorkspaceTest extends SchoolTestCase
{
    public function test_original_income_records_search_exports_attachments_and_safe_deletion(): void
    {
        $base='/api/income-workspace';
        $this->getJson($base.'/records')->assertUnauthorized();
        $this->admin();$this->carry($this->login()->assertOk());
        Storage::fake('local');
        DB::table('filetypes')->delete();
        DB::table('filetypes')->insert(['file_extension'=>'pdf','file_mime'=>'application/pdf','file_size'=>1048576]);
        $headRef=$this->postJson($base.'/heads',['income_category'=>'Donations','description'=>'Community support'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $headRef2=$this->postJson($base.'/heads',['income_category'=>'Rental','description'=>'Facilities'])->assertCreated()->json('ref');
        $head=DB::table('income_head')->where('income_category','Donations')->value('id');
        $this->getJson($base.'/heads')->assertOk()->assertJsonMissingPath('rows.0.id');
        $this->postJson($base.'/heads',['income_category'=>'Donations'])->assertUnprocessable();
        $this->get($base.'/heads/export/csv?q=Donations')->assertOk()->assertSee('Donations');
        $this->get($base.'/heads/export/pdf?q=Donations')->assertOk()->assertHeader('Content-Type','application/pdf');
        $date=today()->toDateString();
        $row=['head_ref'=>$headRef,'name'=>'Synthetic donation','invoice_no'=>'QA-INV-1','date'=>$date,'amount'=>'123.45','note'=>'Synthetic note'];
        $pdf=UploadedFile::fake()->createWithContent('receipt.pdf',"%PDF-1.4\n% synthetic receipt\n");
        $ref=$this->post($base.'/records',$row+['document'=>$pdf],['Accept'=>'application/json'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $id=DB::table('income')->where('invoice_no','QA-INV-1')->value('id');
        $query='?'.http_build_query(['ref'=>$ref]);
        $headQuery='?'.http_build_query(['ref'=>$headRef]);
        $stored=DB::table('income')->where('id',$id)->value('documents');
        $this->assertStringStartsWith('income/',$stored);
        Storage::disk('local')->assertExists($stored);
        $this->get($base.'/records/attachment'.$query)->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $this->get($base.'/records/attachment?ref='.$id)->assertNotFound();
        $this->getJson('/api/finance/income')->assertOk()->assertJsonMissingPath('rows.0.id');
        $this->patchJson('/api/finance/income/'.$id,$row)->assertNotFound();
        $this->get($base.'/records/attachment'.$headQuery)->assertNotFound();
        $this->postJson($base.'/records',['amount'=>'-1']+$row)->assertUnprocessable();
        $this->postJson($base.'/records',['head_ref'=>'999999']+$row)->assertNotFound();
        $this->post($base.'/records',$row+['document'=>UploadedFile::fake()->createWithContent('evil.html','<script>test</script>')],['Accept'=>'application/json'])->assertUnprocessable();
        $this->postJson($base.'/records',['name'=>'Other income','invoice_no'=>'QA-INV-2','head_ref'=>$headRef2,'amount'=>'25.00','date'=>today()->subDays(60)->toDateString()]+$row)->assertCreated();
        $result=$this->getJson($base.'/records?q=QA-INV-1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('amount_total','123.45')->assertJsonPath('rows.0.has_attachment',true)->assertJsonMissingPath('rows.0.id')->assertJsonMissingPath('rows.0.income_head_id');
        $revision=$result->json('rows.0.revision');
        $this->getJson($base.'/search')->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'/search?period=today')->assertOk()->assertJsonPath('total',1)->assertJsonPath('amount_total','123.45');
        $this->getJson($base.'/search?q=Rental')->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?'.http_build_query(['head'=>$headRef]))->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?head='.$head)->assertNotFound();
        $this->getJson($base.'/search?'.http_build_query(['head'=>$ref]))->assertNotFound();
        $this->getJson($base.'/search?period=period&from='.$date.'&to='.$date)->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?period=period&from='.$date.'&to=2000-01-01')->assertUnprocessable();
        $this->get($base.'/search/export/pdf?q=QA-INV-1')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($base.'/search/export/xlsx?q=QA-INV-1')->assertOk();
        $this->get($base.'/records/export/csv?q=QA-INV-1')->assertOk()->assertSee('QA-INV-1');
        $this->deleteJson($base.'/heads'.$headQuery)->assertUnprocessable();
        $this->patchJson($base.'/records'.$query,['revision'=>$revision,'amount'=>'100.00']+$row)->assertOk()->assertJsonMissingPath('id');
        $this->assertDatabaseHas('income',['id'=>$id,'documents'=>$stored,'is_deleted'=>'no','income_head_id'=>$head]);
        $this->patchJson($base.'/records'.$query,['revision'=>$revision]+$row)->assertConflict();
        $current=$this->getJson($base.'/records?q=QA-INV-1')->assertOk()->assertJsonPath('amount_total','100.00')->json('rows.0.revision');
        $this->getJson('/api/finance/income-report')->assertOk()->assertJsonPath('totals.Income','125.00');
        $this->deleteJson($base.'/records'.$query,['revision'=>$current,'confirmed'=>false])->assertUnprocessable();
        $this->deleteJson($base.'/records'.$query,['revision'=>$current,'confirmed'=>true])->assertOk()->assertJsonMissingPath('id');
        $this->assertDatabaseHas('income',['id'=>$id,'is_deleted'=>'yes','documents'=>$stored]);
        Storage::disk('local')->assertExists($stored);
        $this->get($base.'/records/attachment'.$query)->assertNotFound();
        $this->getJson($base.'/search?q=QA-INV-1')->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/finance/income-report')->assertOk()->assertJsonPath('totals.Income','25.00');
        $this->deleteJson($base.'/heads'.$headQuery)->assertUnprocessable();
        $unused=$this->postJson($base.'/heads',['income_category'=>'Unused'])->assertCreated()->json('ref');
        $this->deleteJson($base.'/heads?'.http_build_query(['ref'=>$unused]))->assertOk();
        $this->assertDatabaseHas('income_head',['income_category'=>'Unused','is_deleted'=>'yes']);
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.'/records')->assertForbidden();
        $this->getJson($base.'/search?q=Rental')->assertForbidden();
        $this->postJson($base.'/records',$row)->assertForbidden();
        $searchGrant=DB::table('permission_category')->where('short_code','search_income')->value('id');
        $this->assertNotNull($searchGrant);
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$searchGrant],['can_view'=>1,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.'/search?q=Rental')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.note',null)->assertJsonPath('can_view_attachment',false)->assertJsonPath('actions',[]);
        $this->getJson($base.'/search?q=Synthetic%20note')->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'/records')->assertForbidden();
    }
}
