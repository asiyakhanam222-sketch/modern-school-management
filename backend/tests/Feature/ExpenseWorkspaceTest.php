<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ExpenseWorkspaceTest extends SchoolTestCase
{
    public function test_original_expense_records_search_exports_attachments_and_safe_deletion(): void
    {
        $base='/api/expense-workspace';
        $this->getJson($base.'/records')->assertUnauthorized();
        $this->admin();$this->carry($this->login()->assertOk());
        Storage::fake('local');
        DB::table('filetypes')->delete();
        DB::table('filetypes')->insert(['file_extension'=>'pdf','file_mime'=>'application/pdf','file_size'=>1048576]);
        $headRef=$this->postJson($base.'/heads',['exp_category'=>'Supplies','description'=>'Office purchase'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $headRef2=$this->postJson($base.'/heads',['exp_category'=>'Services','description'=>'Facilities'])->assertCreated()->json('ref');
        $head=DB::table('expense_head')->where('exp_category','Supplies')->value('id');
        $this->getJson($base.'/heads?q=Supplies&sort=name&page=1')->assertOk()->assertJsonPath('total',1)->assertJsonMissingPath('rows.0.id');
        $this->postJson($base.'/heads',['exp_category'=>'Supplies'])->assertUnprocessable();
        $this->get($base.'/heads/export/csv?q=Supplies')->assertOk()->assertSee('Supplies');
        $this->get($base.'/heads/export/pdf?q=Supplies')->assertOk()->assertHeader('Content-Type','application/pdf');
        $date=today()->toDateString();
        $row=['head_ref'=>$headRef,'name'=>'Synthetic expense','invoice_no'=>'QA-INV-1','date'=>$date,'amount'=>'123.45','note'=>'Synthetic note'];
        $pdf=UploadedFile::fake()->createWithContent('receipt.pdf',"%PDF-1.4\n% synthetic receipt\n");
        $ref=$this->post($base.'/records',$row+['document'=>$pdf],['Accept'=>'application/json'])->assertCreated()->assertJsonMissingPath('id')->json('ref');
        $id=DB::table('expenses')->where('invoice_no','QA-INV-1')->value('id');
        $query='?'.http_build_query(['ref'=>$ref]);
        $headQuery='?'.http_build_query(['ref'=>$headRef]);
        $stored=DB::table('expenses')->where('id',$id)->value('documents');
        $this->assertStringStartsWith('expense/',$stored);
        Storage::disk('local')->assertExists($stored);
        $this->get($base.'/records/attachment'.$query)->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
        $this->get($base.'/records/attachment?ref='.$id)->assertNotFound();
        $this->getJson('/api/finance/expenses')->assertOk()->assertJsonMissingPath('rows.0.id');
        $this->patchJson('/api/finance/expenses/'.$id,$row)->assertNotFound();
        $this->get($base.'/records/attachment'.$headQuery)->assertNotFound();
        $this->postJson($base.'/records',['amount'=>'-1']+$row)->assertUnprocessable();
        $this->postJson($base.'/records',['head_ref'=>'999999']+$row)->assertNotFound();
        $foreignRef=$this->postJson('/api/income-workspace/heads',['income_category'=>'Cross-resource check'])->assertCreated()->json('ref');
        $this->postJson($base.'/records',['head_ref'=>$foreignRef]+$row)->assertNotFound();
        $this->post($base.'/records',$row+['document'=>UploadedFile::fake()->createWithContent('evil.html','<script>test</script>')],['Accept'=>'application/json'])->assertUnprocessable();
        $this->postJson($base.'/records',['name'=>'Other expense','invoice_no'=>'QA-INV-2','head_ref'=>$headRef2,'amount'=>'25.00','date'=>today()->subDays(60)->toDateString()]+$row)->assertCreated();
        $result=$this->getJson($base.'/records?q=QA-INV-1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('amount_total','123.45')->assertJsonPath('rows.0.has_attachment',true)->assertJsonMissingPath('rows.0.id')->assertJsonMissingPath('rows.0.exp_head_id');
        $revision=$result->json('rows.0.revision');
        $this->getJson($base.'/search')->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'/search?period=today')->assertOk()->assertJsonPath('total',1)->assertJsonPath('amount_total','123.45');
        $this->getJson($base.'/search?q=Services')->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?'.http_build_query(['head'=>$headRef]))->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?head='.$head)->assertNotFound();
        $this->getJson($base.'/search?'.http_build_query(['head'=>$ref]))->assertNotFound();
        $this->getJson($base.'/search?'.http_build_query(['head'=>$foreignRef]))->assertNotFound();
        $this->getJson($base.'/search?period=period&from='.$date.'&to='.$date)->assertOk()->assertJsonPath('total',1);
        $this->getJson($base.'/search?period=period&from='.$date.'&to=2000-01-01')->assertUnprocessable();
        $this->get($base.'/search/export/pdf?q=QA-INV-1')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($base.'/search/export/xlsx?q=QA-INV-1')->assertOk();
        $this->get($base.'/records/export/csv?q=QA-INV-1')->assertOk()->assertSee('QA-INV-1');
        $this->deleteJson($base.'/heads'.$headQuery)->assertUnprocessable();
        $this->patchJson($base.'/records'.$query,['revision'=>$revision,'amount'=>'100.00']+$row)->assertOk()->assertJsonMissingPath('id');
        $this->assertDatabaseHas('expenses',['id'=>$id,'documents'=>$stored,'is_deleted'=>'no','exp_head_id'=>$head]);
        $this->patchJson($base.'/records'.$query,['revision'=>$revision]+$row)->assertConflict();
        $current=$this->getJson($base.'/records?q=QA-INV-1')->assertOk()->assertJsonPath('amount_total','100.00')->json('rows.0.revision');
        $this->getJson('/api/finance/expense-report')->assertOk()->assertJsonPath('totals.Expenses','125.00');
        $replacement=UploadedFile::fake()->createWithContent('updated-receipt.pdf',"%PDF-1.4\n% synthetic corrected receipt\n");
        $this->post($base.'/records'.$query,['_method'=>'PATCH','revision'=>$current,'document'=>$replacement,'amount'=>'100.00']+$row,['Accept'=>'application/json'])->assertOk()->assertJsonMissingPath('id');
        $updatedPath=DB::table('expenses')->where('id',$id)->value('documents');
        $this->assertNotSame($stored,$updatedPath);
        Storage::disk('local')->assertExists($stored);
        Storage::disk('local')->assertExists($updatedPath);
        $this->get($base.'/records/attachment'.$query)->assertOk();
        $current=$this->getJson($base.'/records?q=QA-INV-1')->assertOk()->json('rows.0.revision');
        $this->deleteJson($base.'/records'.$query,['revision'=>$current,'confirmed'=>false])->assertUnprocessable();
        $this->deleteJson($base.'/records'.$query,['revision'=>$current,'confirmed'=>true])->assertOk()->assertJsonMissingPath('id');
        $this->assertDatabaseHas('expenses',['id'=>$id,'is_deleted'=>'yes','documents'=>$updatedPath]);
        Storage::disk('local')->assertExists($updatedPath);
        Storage::disk('local')->assertExists($stored);
        $this->get($base.'/records/attachment'.$query)->assertNotFound();
        $this->getJson($base.'/search?q=QA-INV-1')->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/finance/expense-report')->assertOk()->assertJsonPath('totals.Expenses','25.00');
        $this->deleteJson($base.'/heads'.$headQuery)->assertUnprocessable();
        $unused=$this->postJson($base.'/heads',['exp_category'=>'Unused'])->assertCreated()->json('ref');
        $this->deleteJson($base.'/heads?'.http_build_query(['ref'=>$unused]))->assertOk();
        $this->assertDatabaseHas('expense_head',['exp_category'=>'Unused','is_deleted'=>'yes']);
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.'/records')->assertForbidden();
        $this->getJson($base.'/search?q=Services')->assertForbidden();
        $this->postJson($base.'/records',$row)->assertForbidden();
        $searchGrant=DB::table('permission_category')->where('short_code','search_expense')->value('id');
        $this->assertNotNull($searchGrant);
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$searchGrant],['can_view'=>1,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.'/search?q=Services')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.note',null)->assertJsonPath('can_view_attachment',false)->assertJsonPath('actions',[]);
        $this->getJson($base.'/search?q=Synthetic%20note')->assertOk()->assertJsonPath('total',0);
        $this->getJson($base.'/records')->assertForbidden();
    }

    public function test_all_original_expense_search_periods_and_head_edit(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-23 12:00:00',config('app.timezone')));
        $this->admin();$this->carry($this->login()->assertOk());
        $base='/api/expense-workspace';
        $head=$this->postJson($base.'/heads',['exp_category'=>'Original category','description'=>'Original note'])->assertCreated()->json('ref');
        $query='?'.http_build_query(['ref'=>$head]);
        $this->patchJson($base.'/heads'.$query,['exp_category'=>'Updated category','description'=>'Updated head note'])->assertOk()->assertJsonMissingPath('id');
        $this->getJson($base.'/heads?q=Updated&sort=name&page=1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.exp_category','Updated category')->assertJsonPath('rows.0.description','Updated head note');
        foreach(['2026-12-23','2026-12-15','2026-11-15','2026-08-01','2026-01-01','2025-12-31'] as $index=>$date){
            $this->postJson($base.'/records',['head_ref'=>$head,'name'=>'Period fixture '.$index,'amount'=>'10.00','date'=>$date])->assertCreated()->assertJsonMissingPath('id');
        }
        $periods=[
            'today'=>['2026-12-23','2026-12-23',1],
            'this_week'=>['2026-12-21','2026-12-27',1],
            'last_week'=>['2026-12-14','2026-12-20',1],
            'this_month'=>['2026-12-01','2026-12-31',2],
            'last_month'=>['2026-11-01','2026-11-30',1],
            'last_3_month'=>['2026-10-01','2026-12-31',3],
            'last_6_month'=>['2026-07-01','2026-12-31',4],
            'last_12_month'=>['2026-01-01','2026-12-31',5],
            'this_year'=>['2026-01-01','2026-12-31',5],
            'last_year'=>['2025-01-01','2025-12-31',1],
        ];
        foreach($periods as $period=>[$from,$to,$count]){
            $this->getJson($base.'/search?'.http_build_query(['period'=>$period,'head'=>$head]))
                ->assertOk()->assertJsonPath('from',$from)->assertJsonPath('to',$to)
                ->assertJsonPath('total',$count)->assertJsonPath('amount_total',number_format($count*10,2,'.',''));
        }
        $this->getJson($base.'/search?period=period&from=2026-12-15&to=2026-12-23')
            ->assertOk()->assertJsonPath('total',2)->assertJsonPath('amount_total','20.00');
        $this->getJson($base.'/search?period=period')->assertUnprocessable();
        $this->travelBack();
    }
}
