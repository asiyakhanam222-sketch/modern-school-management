<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
class AnnualCalendarTest extends SchoolTestCase{
 private function path(string $p,array $params=[]):string{return '/api/annual-calendar/'.$p.($params?'?'.http_build_query($params):'');}
 public function test_original_holiday_types_and_calendar_fields():void{
  $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
  $types=$this->getJson($this->path('types'))->assertOk()->assertJsonCount(3,'rows')->json('rows');
  $protected=$types[0]['ref'];$this->deleteJson($this->path('types',['ref'=>$protected]),['confirmed'=>true])->assertUnprocessable();
  $custom=$this->postJson($this->path('types'),['confirmed'=>true,'name'=>'School Event'])->assertOk()->json('ref');
  $this->postJson($this->path('types'),['confirmed'=>true,'name'=>'school event'])->assertUnprocessable();
  $session=$this->getJson($this->path('events'))->assertOk()->json('session_ref');
  $body=['confirmed'=>true,'session_ref'=>$session,'type_ref'=>$custom,'from_date'=>'2026-12-24','to_date'=>'2026-12-25','description'=>'Winter event','front_site'=>true];
  $ref=$this->postJson($this->path('events'),$body)->assertOk()->json('ref');
  $this->getJson($this->path('events',['to'=>'2026-12-24']))->assertOk()->assertJsonCount(1,'rows');
  $this->getJson($this->path('events',['from'=>'2026-12-26']))->assertOk()->assertJsonCount(0,'rows');
  $this->getJson($this->path('events',['from'=>'2026-12-26','to'=>'2026-12-24']))->assertUnprocessable();
  $this->getJson($this->path('events',['q'=>'Winter','front'=>'no']))->assertOk()->assertJsonCount(0,'rows');
  $this->getJson($this->path('events',['q'=>'Winter']))->assertOk()->assertJsonCount(1,'rows');
  $this->patchJson($this->path('types',['ref'=>$custom]),['confirmed'=>true,'name'=>'Winter Activity'])->assertOk();
  DB::enableQueryLog(); DB::flushQueryLog();
  $this->getJson($this->path('types'))->assertOk()->assertJsonCount(4,'rows');
  $usageQueries=collect(DB::getQueryLog())->filter(fn($query)=>str_contains(strtolower($query['query']),'annual_calendar')&&str_contains(strtolower($query['query']),'count('));
  $this->assertCount(1,$usageQueries);
  DB::disableQueryLog();
  $this->getJson($this->path('types',['q'=>'Winter Activity']))->assertOk()->assertJsonPath('rows.0.used',1);
  $this->patchJson($this->path('events',['ref'=>$ref]),['confirmed'=>false]+$body)->assertUnprocessable();
  $this->getJson('/api/dashboard/events?month=2026-12')->assertOk()->assertJsonFragment(['title'=>'Winter Activity','description'=>'Winter event','type'=>'holiday','can_edit'=>false,'can_delete'=>false]);
  $this->getJson($this->path('events',['type'=>$custom,'front'=>'yes']))->assertOk()->assertJsonPath('rows.0.description','Winter event')->assertJsonPath('rows.0.front_site',true)->assertJsonMissingPath('rows.0.id');
  $this->patchJson($this->path('events',['ref'=>$ref]),['from_date'=>'2026-12-26']+$body)->assertUnprocessable();
  $this->patchJson($this->path('events',['ref'=>$ref]),['description'=>'Updated event']+$body)->assertOk();
  $this->patchJson($this->path('events',['ref'=>'1']),$body)->assertNotFound();
  $this->deleteJson($this->path('types',['ref'=>$custom]),['confirmed'=>true])->assertUnprocessable();
  $this->get($this->path('events/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->get($this->path('types/export/xlsx'))->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  $this->postJson('/api/academics/context',['session_id'=>23])->assertOk();
  $this->getJson($this->path('events'))->assertJsonCount(0,'rows');
  $this->patchJson($this->path('events',['ref'=>$ref]),$body)->assertStatus(409);
  $this->postJson('/api/academics/context',['session_id'=>22])->assertOk();
  $this->deleteJson($this->path('events',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session])->assertOk();
  $this->deleteJson($this->path('types',['ref'=>$custom]),['confirmed'=>true])->assertOk();
 }
}

