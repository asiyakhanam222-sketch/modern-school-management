<?php
namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};

class InventoryTest extends SchoolTestCase
{
    private function path(string $p,array $q=[]):string{return '/api/inventory/'.$p.($q?'?'.http_build_query($q):'');}
    public function test_inventory_stock_issue_return_and_guards():void
    {
        Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());
        $cat=['confirmed'=>true,'name'=>'Stationery','description'=>'Supplies'];
        $c=$this->postJson($this->path('categories'),$cat)->assertOk()->json('ref');
        $this->postJson($this->path('categories'),$cat)->assertUnprocessable();
        $other=$this->postJson($this->path('categories'),['name'=>'Other']+$cat)->assertOk()->json('ref');
        $store=$this->postJson($this->path('stores'),['confirmed'=>true,'name'=>'Main','code'=>'M1','description'=>'Main store'])->assertOk()->json('ref');
        $supplier=$this->postJson($this->path('suppliers'),['confirmed'=>true,'name'=>'Vendor','phone'=>'9876543210','email'=>'vendor@example.test','address'=>'Town','contact_person_name'=>'Contact','contact_person_phone'=>'1234567890','contact_person_email'=>'contact@example.test','description'=>'Description'])->assertOk()->json('ref');
        $item=['confirmed'=>true,'category_ref'=>$c,'name'=>'Pens','unit'=>'pieces','description'=>'Blue pens'];
        $i=$this->postJson($this->path('items'),$item)->assertOk()->json('ref');
        $this->postJson($this->path('items',['ref'=>'1']),$item)->assertNotFound();
        $this->getJson($this->path('items',['category'=>$c,'q'=>'Pens']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.available',0)->assertJsonMissingPath('rows.0.id');
        // The actual issue form cannot issue a newly catalogued item with no stock.
        $initial=$this->getJson($this->path('issues'))->assertOk()->assertJsonPath('workflow.stock',true)->assertJsonPath('options.items.0.available',0)->json();
        $this->assertContains($initial['issuer_ref'],array_column($initial['options']['staff'],'ref'));
        $this->assertSame($c,$initial['options']['items'][0]['category_ref']);
        $recipient=$initial['options']['staff'][0];
        $emptyIssue=['confirmed'=>1,'category_ref'=>$c,'item_ref'=>$i,'role_ref'=>$recipient['roles'][0],'issue_to_ref'=>$recipient['ref'],'issue_by_ref'=>$initial['issuer_ref'],'quantity'=>1,'issue_date'=>today()->toDateString(),'return_date'=>'','note'=>''];
        $this->post($this->path('issues'),$emptyIssue,['Accept'=>'application/json'])->assertUnprocessable()->assertJsonValidationErrors('record');
        $this->assertDatabaseCount('item_issue',0);
        $stock=['confirmed'=>true,'item_ref'=>$i,'category_ref'=>$c,'store_ref'=>$store,'supplier_ref'=>$supplier,'symbol'=>'+','quantity'=>12,'purchase_price'=>25,'date'=>today()->toDateString(),'description'=>'Invoice'];
        $s=$this->post($this->path('stock'),['confirmed'=>1,'file'=>UploadedFile::fake()->createWithContent('invoice.pdf',"%PDF-1.4\n%%EOF")]+$stock,['Accept'=>'application/json'])->assertOk()->json('ref');
        $this->get($this->path('stock/file',['ref'=>$s]))->assertOk();
        $deduct=$this->postJson($this->path('stock'),['symbol'=>'-','quantity'=>2]+$stock)->assertOk()->json('ref');
        $this->postJson($this->path('stock'),['category_ref'=>$other]+$stock)->assertUnprocessable();
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.available',10);
        $options=$this->getJson($this->path('issues'))->assertOk()->json('options');
        $staff=$options['staff'][0];$role=$staff['roles'][0];$this->assertNotEmpty($options['roles']);
        $issue=['confirmed'=>true,'category_ref'=>$c,'item_ref'=>$i,'role_ref'=>$role,'issue_to_ref'=>$staff['ref'],'issue_by_ref'=>$staff['ref'],'quantity'=>4,'issue_date'=>today()->toDateString(),'return_date'=>today()->addDay()->toDateString(),'note'=>'Class use'];
        $issued=$this->post($this->path('issues'),['confirmed'=>1]+$issue,['Accept'=>'application/json'])->assertOk()->json('ref');
        $this->getJson($this->path('issues',['state'=>'issued']))->assertOk()->assertJsonPath('rows.0.status','Issued')->assertJsonPath('total',1);
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.available',6);
        $this->postJson($this->path('issues'),['quantity'=>7]+$issue)->assertUnprocessable();
        $this->post($this->path('issues',['ref'=>$issued]),['confirmed'=>1,'quantity'=>5]+$issue,['Accept'=>'application/json'])->assertOk();
        $this->getJson($this->path('issues',['q'=>'Pens','category'=>$c]))->assertOk()->assertJsonPath('rows.0.quantity',5);
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.available',5);
        $this->post($this->path('issues',['ref'=>$issued]),['confirmed'=>1,'quantity'=>4]+$issue,['Accept'=>'application/json'])->assertOk();
        $this->getJson($this->path('stores'))->assertOk()->assertJsonPath('rows.0.name','Main');
        $this->getJson($this->path('suppliers'))->assertOk()->assertJsonPath('rows.0.name','Vendor');
        $this->getJson($this->path('categories'))->assertOk()->assertJsonPath('total',2);
        $this->post($this->path('categories',['ref'=>$c]),['confirmed'=>1,'name'=>'Stationery revised','description'=>'Updated'],['Accept'=>'application/json'])->assertOk();
        $this->post($this->path('items',['ref'=>$i]),['confirmed'=>1,'description'=>'Updated pens']+$item,['Accept'=>'application/json'])->assertOk();
        $this->post($this->path('stores',['ref'=>$store]),['confirmed'=>1,'name'=>'Main revised','code'=>'M2'],['Accept'=>'application/json'])->assertOk();
        $this->post($this->path('suppliers',['ref'=>$supplier]),['confirmed'=>1,'name'=>'Vendor revised','email'=>'vendor@example.test'],['Accept'=>'application/json'])->assertOk();
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.category','Stationery revised')->assertJsonPath('rows.0.description','Updated pens');
        $this->getJson($this->path('stock'))->assertOk()->assertJsonPath('rows.0.store','Main revised')->assertJsonPath('rows.0.supplier','Vendor revised');
        $this->post($this->path('stock',['ref'=>$deduct]),['confirmed'=>1,'symbol'=>'-','quantity'=>1]+$stock,['Accept'=>'application/json'])->assertOk();
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.available',7);
        $this->post($this->path('stock',['ref'=>$deduct]),['confirmed'=>1,'symbol'=>'-','quantity'=>2]+$stock,['Accept'=>'application/json'])->assertOk();
        $this->postJson($this->path('stock',['ref'=>$s]),['quantity'=>4]+$stock)->assertUnprocessable();
        $this->deleteJson($this->path('stock',['ref'=>$s]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('categories',['ref'=>$c]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('items',['ref'=>$i]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('stores',['ref'=>$store]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('suppliers',['ref'=>$supplier]),['confirmed'=>true])->assertUnprocessable();
        $this->postJson($this->path('issues/return',['ref'=>$issued]),['confirmed'=>true])->assertOk();
        $this->getJson($this->path('items'))->assertOk()->assertJsonPath('rows.0.available',10);
        $this->getJson($this->path('issues',['state'=>'returned']))->assertOk()->assertJsonPath('rows.0.status','Returned');
        $this->postJson($this->path('issues/return',['ref'=>$issued]),['confirmed'=>true])->assertUnprocessable();
        $this->deleteJson($this->path('issues',['ref'=>$issued]),['confirmed'=>true])->assertUnprocessable();
        $this->get($this->path('items/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($this->path('stock',['to'=>today()->toDateString()]))->assertOk()->assertJsonPath('total',2);
        $this->deleteJson($this->path('categories',['ref'=>$other]),['confirmed'=>true])->assertOk();
    }
}


