<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Hash,Storage};
class HomeworkTest extends SchoolTestCase{
 private function path(string $p,array $params=[]):string{return '/api/homework/'.$p.($params?'?'.http_build_query($params):'');}
 public function test_homework_evaluation_and_daily_assignment_are_scoped():void{
  Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);DB::table('subjects')->insert(['id'=>1,'name'=>'Science','code'=>'SCI']);DB::table('subject_groups')->insert(['id'=>22,'session_id'=>22,'name'=>'Science group']);DB::table('subject_group_class_sections')->insert(['id'=>22,'session_id'=>22,'subject_group_id'=>22,'class_section_id'=>1]);DB::table('subject_group_subjects')->insert(['id'=>22,'session_id'=>22,'subject_group_id'=>22,'subject_id'=>1]);
  DB::table('students')->insert([['id'=>1,'firstname'=>'QA','admission_no'=>'ADM1','is_active'=>'yes','parent_id'=>4],['id'=>2,'firstname'=>'Other','admission_no'=>'ADM2','is_active'=>'yes','parent_id'=>null]]);foreach([1,2]as $id)DB::table('student_session')->insert(['student_id'=>$id,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
  $d=$this->getJson($this->path('homework'))->assertOk()->json();$session=$d['session_ref'];$course=$d['courses'][0];$common=['confirmed'=>true,'session_ref'=>$session,'pair_ref'=>$course['pair_ref'],'course_ref'=>$course['course_ref']];$payload=$common+['homework_date'=>today()->toDateString(),'submit_date'=>today()->addDay()->toDateString(),'description'=>'Science homework','marks'=>10];
  $ref=$this->post($this->path('homework'),$payload+['file'=>UploadedFile::fake()->create('task.pdf',2,'application/pdf')],['Accept'=>'application/json'])->assertOk()->json('ref');
  $this->getJson($this->path('homework'))->assertOk()->assertJsonPath('rows.0.ref',$ref)->assertJsonMissingPath('rows.0.id');$this->get($this->path('file',['kind'=>'homework','ref'=>$ref]))->assertOk();$this->getJson($this->path('homework/detail',['ref'=>'1']))->assertNotFound();
  $this->postJson($this->path('homework',['ref'=>$ref]),['description'=>'Updated science']+$payload)->assertOk();
  $detail=$this->getJson($this->path('homework/detail',['ref'=>$ref]))->assertOk()->assertJsonCount(2,'roster')->json();$en=$detail['roster'][0]['ref'];
  $this->postJson($this->path('homework/evaluate',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'evaluation_date'=>today()->toDateString(),'rows'=>[['ref'=>$en,'marks'=>11,'note'=>'Invalid','status'=>'completed']]])->assertUnprocessable();
  DB::table('permission_student')->where('short_code','homework')->update(['student'=>1,'parent'=>1]);DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
  foreach(['student'=>3,'parent'=>4]as $role=>$id){DB::table('portal_users')->insert(['id'=>$id,'user_id'=>1,'username'=>$role,'role'=>$role,'is_active'=>'yes']);$u=new User;$u->portal_user_id=$id;$u->email=$role.'@example.test';$u->password=Hash::make($this->secret);$u->name=$role;$u->save();}
  $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
  $this->getJson($this->path('homework/detail',['ref'=>$ref]))->assertOk()->assertJsonCount(0,'roster')->assertJsonPath('self.student','QA')->assertJsonPath('can_submit',true);
  $this->post($this->path('submit',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'message'=>'My answers','file'=>UploadedFile::fake()->create('answers.pdf',2,'application/pdf')],['Accept'=>'application/json'])->assertOk();
  $daily=$this->post($this->path('daily'),$common+['title'=>'Daily work','description'=>'Science notes','file'=>UploadedFile::fake()->create('daily.pdf',2,'application/pdf')],['Accept'=>'application/json'])->assertOk()->json('ref');
  $this->getJson($this->path('daily'))->assertOk()->assertJsonPath('rows.0.title','Daily work');$this->get($this->path('file',['kind'=>'daily','ref'=>$daily]))->assertOk();$this->postJson($this->path('homework'),$payload)->assertForbidden();
  $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
  $roster=$this->getJson($this->path('homework/detail',['ref'=>$ref]))->assertOk()->json('roster');$student=collect($roster)->firstWhere('student','QA');$this->get($this->path('file',['kind'=>'submission','ref'=>$student['submission']['ref']]))->assertOk();
  $this->postJson($this->path('homework/evaluate',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'evaluation_date'=>today()->toDateString(),'rows'=>[['ref'=>$student['ref'],'status'=>'completed','marks'=>8,'note'=>'Good']]])->assertOk();
  $this->postJson($this->path('daily/evaluate',['ref'=>$daily]),['confirmed'=>true,'session_ref'=>$session,'evaluation_date'=>today()->toDateString(),'remark'=>'Well done'])->assertOk();
  $this->deleteJson($this->path('homework',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session])->assertUnprocessable();$this->get($this->path('daily/export/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('parent','parent')->assertOk());
  $this->getJson($this->path('homework/detail',['ref'=>$ref]))->assertOk()->assertJsonPath('self.status','completed')->assertJsonPath('can_submit',false);$this->getJson($this->path('daily/detail',['ref'=>$daily]))->assertOk()->assertJsonPath('remark','Well done');
  $this->postJson($this->path('submit',['ref'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'message'=>'No'])->assertForbidden();
 }
}
