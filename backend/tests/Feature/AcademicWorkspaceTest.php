<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
class AcademicWorkspaceTest extends SchoolTestCase{
 private function path(string $module,array $params=[]):string{return '/api/academics/workspace/'.$module.($params?'?'.http_build_query($params):'');}
 public function test_opaque_academics_workspace_and_dropdown_refs():void{
  $this->admin();$this->carry($this->login()->assertOk());
  $this->postJson('/api/academics/sessions/22/activate')->assertOk();
  $o=$this->getJson($this->path('classes/options'))->assertOk()->json();
  $session=$o['context']['current'];$this->assertIsString($session);
  $s=$this->postJson($this->path('sections'),['confirmed'=>true,'section'=>'A'])->assertCreated()->json('ref');
  $this->assertIsString($s);
  $c=$this->postJson($this->path('classes'),['confirmed'=>true,'class'=>'Five','section_refs'=>[$s]])->assertCreated()->json('ref');
  $this->getJson($this->path('classes',['ref'=>$c]))->assertOk()->assertJsonPath('data.section_refs.0',$s)->assertJsonMissingPath('data.id');
  $this->getJson($this->path('classes/options'))->assertOk()->assertJsonPath('sections.0.ref',$s)->assertJsonMissingPath('sections.0.id');
  $this->getJson($this->path('classes',['ref'=>'1']))->assertNotFound();
  $this->getJson($this->path('classes',['ref'=>$s]))->assertNotFound();
  $this->getJson($this->path('classes',['section_id'=>1]))->assertNotFound();
  $this->patchJson($this->path('classes',['ref'=>$c]),['confirmed'=>true,'class'=>'Six','section_refs'=>[$s]])->assertOk();
  $this->postJson($this->path('subjects'),['confirmed'=>true,'name'=>'Science','type'=>'theory'])->assertUnprocessable();
  $sub=$this->postJson($this->path('subjects'),['confirmed'=>true,'name'=>'Science','type'=>'theory','code'=>'SCI'])->assertCreated()->json('ref');
  $opts=$this->getJson($this->path('subject-groups/options'))->assertOk()->json();
  $pair=$opts['pairs'][0]['ref'];
  $g=$this->postJson($this->path('subject-groups'),['confirmed'=>true,'session_ref'=>$session,'name'=>'Science group','class_section_refs'=>[$pair],'subject_refs'=>[$sub],'description'=>'Description'])->assertCreated()->json('ref');
  $this->getJson($this->path('subject-groups',['pair_ref'=>$pair]))->assertOk()->assertJsonPath('data.0.ref',$g);
  $this->getJson($this->path('context'))->assertOk()->assertJsonPath('current',$session);
  $this->postJson($this->path('context'),['session_ref'=>$session])->assertOk()->assertJsonPath('current',$session);
  DB::table('students')->insert(['id'=>1,'firstname'=>'QA','admission_no'=>'TEST','is_active'=>'yes']);
  DB::table('student_session')->insert(['id'=>1,'student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0,'is_alumni'=>0]);
  $members=$this->getJson($this->path('members',['ref'=>$g]))->assertOk()->json('students.data');
  $this->postJson($this->path('members',['ref'=>$g]),['confirmed'=>true,'session_ref'=>$session,'changes'=>[['ref'=>$members[0]['ref'],'assigned'=>true]]])->assertOk();
  $this->getJson($this->path('members',['ref'=>$g]))->assertOk()->assertJsonMissingPath('students.data.0.id');
  $copy=(array)DB::table('staff')->first();unset($copy['id']);$copy['employee_id']='QA-T1';$teacher=DB::table('staff')->insertGetId($copy);DB::table('staff_roles')->insert(['role_id'=>2,'staff_id'=>$teacher]);
  $copy['employee_id']='QA-T2';$teacher2=DB::table('staff')->insertGetId($copy);DB::table('staff_roles')->insert(['role_id'=>2,'staff_id'=>$teacher2]);
  $teachers=$this->getJson($this->path('class-teachers/options'))->assertOk()->json('teachers');
  $teacherRefs=array_column($teachers,'ref');$this->assertCount(2,$teacherRefs);
  $this->postJson($this->path('class-teachers'),['confirmed'=>true,'session_ref'=>$session,'class_section_ref'=>$pair,'staff_refs'=>[$teacherRefs[0]]])->assertCreated();
  $this->getJson($this->path('teacher-roster',['pair_ref'=>$pair]))->assertOk()->assertJsonPath('staff_refs.0',$teacherRefs[0]);
  $this->postJson($this->path('teacher-roster',['pair_ref'=>$pair]),['confirmed'=>true,'session_ref'=>$session,'staff_refs'=>$teacherRefs])->assertOk();
  $this->assertDatabaseCount('class_teacher',2);
  $this->postJson($this->path('teacher-roster',['pair_ref'=>$pair]),['confirmed'=>true,'session_ref'=>$session,'staff_refs'=>[$teacherRefs[1]]])->assertOk();
  $this->assertDatabaseCount('class_teacher',1);
  $schedule=$this->getJson($this->path('timetable/options'))->assertOk()->json();
  $this->assertSame($pair,$schedule['courses'][0]['pair_ref']);
  $this->assertSame($g,$schedule['courses'][0]['subject_group_ref']);
  $period=$this->postJson($this->path('timetable'),['confirmed'=>true,'session_ref'=>$session,'class_section_ref'=>$pair,'subject_group_subject_ref'=>$schedule['courses'][0]['ref'],'staff_ref'=>$teacherRefs[0],'day'=>'Monday','start_time'=>'09:00','end_time'=>'10:00','room_no'=>'A1'])->assertCreated()->json('ref');
  $this->getJson($this->path('timetable',['subject_group_ref'=>$g,'pair_ref'=>$pair]))->assertOk()->assertJsonPath('data.0.ref',$period);
  $this->get($this->path('timetable/export/pdf',['pair_ref'=>$pair]))->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->get($this->path('classes/export/xlsx'))->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  $target=$this->getJson($this->path('promotions/options'))->assertOk()->json('targets.0.ref');
  DB::table('students')->where('id',1)->update(['father_name'=>'QA parent','dob'=>'2012-01-01']);
  $promotion=$this->getJson($this->path('promotions',['pair_ref'=>$pair,'target_session_ref'=>$target,'target_class_section_ref'=>$pair]))->assertOk()->assertJsonPath('data.0.father_name','QA parent')->assertJsonPath('data.0.dob','2012-01-01')->json('data.0.ref');
  $this->postJson($this->path('promotions'),['confirmed'=>true,'session_ref'=>$session,'class_section_ref'=>$pair,'target_class_section_ref'=>$pair,'target_session_ref'=>$target,'decisions'=>[['enrollment_ref'=>$promotion,'outcome'=>'pass']]])->assertCreated()->assertJsonPath('pass',1);
  foreach(['classes','sections','subjects','subject-groups','class-teachers','timetable','teacher-timetable','promotions'] as $m)$this->getJson($this->path($m.'/options'))->assertOk();
 }
}


