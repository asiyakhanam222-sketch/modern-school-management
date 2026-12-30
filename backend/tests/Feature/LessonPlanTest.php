<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use App\Models\User;
use Carbon\CarbonImmutable;
class LessonPlanTest extends SchoolTestCase
{
 private function path(string $p,array $params=[]):string{return '/api/lesson-plan/'.$p.($params?'?'.http_build_query($params):'');}
 public function test_original_lesson_topic_copy_status_and_weekly_plan():void{
  Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());
  $this->postJson('/api/academics/sessions/22/activate')->assertOk();
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);DB::table('subjects')->insert(['id'=>1,'name'=>'Science','code'=>'SCI']);
  foreach([22,23] as $s){DB::table('subject_groups')->insert(['id'=>$s,'session_id'=>$s,'name'=>'Science group']);DB::table('subject_group_class_sections')->insert(['id'=>$s,'session_id'=>$s,'subject_group_id'=>$s,'class_section_id'=>1]);DB::table('subject_group_subjects')->insert(['id'=>$s,'session_id'=>$s,'subject_group_id'=>$s,'subject_id'=>1]);}
  $teacher=(array)DB::table('staff')->first();unset($teacher['id']);$teacher['employee_id']='TEACHER-TEST';$teacherId=DB::table('staff')->insertGetId($teacher);DB::table('staff_roles')->insert(['staff_id'=>$teacherId,'role_id'=>2]);
  DB::table('students')->insert(['id'=>1,'firstname'=>'QA','admission_no'=>'ADM1','is_active'=>'yes','parent_id'=>4]);
  DB::table('student_session')->insert(['student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
  DB::table('subject_timetable')->insert(['id'=>1,'session_id'=>22,'class_id'=>1,'section_id'=>1,'subject_group_id'=>22,'subject_group_subject_id'=>22,'staff_id'=>$teacherId,'day'=>'Monday','start_time'=>'09:00:00','end_time'=>'10:00:00','time_from'=>'09:00','time_to'=>'10:00','room_no'=>'Lab']);
  DB::table('lesson')->insert(['id'=>10,'session_id'=>23,'subject_group_subject_id'=>23,'subject_group_class_sections_id'=>23,'name'=>'Old lesson']);
  DB::table('topic')->insert(['id'=>10,'session_id'=>23,'lesson_id'=>10,'name'=>'Old topic','status'=>1,'complete_date'=>'2026-01-01']);
  $data=$this->getJson($this->path('lessons'))->assertOk()->json();$session=$data['session_ref'];$course=$data['courses'][0];
  $common=['confirmed'=>true,'session_ref'=>$session,'assignment_ref'=>$course['assignment_ref'],'course_ref'=>$course['course_ref']];
  $l=$this->postJson($this->path('lessons'),$common+['names'=>['Atoms','Matter']])->assertOk()->json('refs.0');
  $t=$this->postJson($this->path('topics'),['confirmed'=>true,'session_ref'=>$session,'lesson_ref'=>$l,'names'=>['Elements','Molecules']])->assertOk()->json('refs.0');
  $this->patchJson($this->path('lessons',['ref'=>$l]),$common+['name'=>'Atomic structure'])->assertOk();
  $this->getJson($this->path('status',['assignment'=>$course['assignment_ref'],'course'=>$course['course_ref']]))->assertOk()->assertJsonPath('rows.0.name','Atomic structure')->assertJsonCount(2,'rows.0.topics')->assertJsonMissingPath('rows.0.id');
  $this->patchJson($this->path('status',['ref'=>$t]),['confirmed'=>true,'session_ref'=>$session,'complete'=>true,'complete_date'=>'2026-12-20'])->assertOk();
  $this->getJson($this->path('status'))->assertJsonPath('rows.0.topics.0.complete',true);
  $this->deleteJson($this->path('lessons',['ref'=>$l]),['confirmed'=>true,'session_ref'=>$session])->assertUnprocessable();
  $old=collect($data['sessions'])->firstWhere('name',DB::table('academic_sessions')->where('id',23)->value('session'))['ref'];
  $source=$this->getJson($this->path('copy',['source'=>$old]))->assertOk()->json();$oldCourse=$source['courses'][0];$oldTopic=$source['rows'][0]['topics'][0]['ref'];
  $copy=$common+['source_ref'=>$old,'source_assignment'=>$oldCourse['assignment_ref'],'source_course'=>$oldCourse['course_ref'],'topics'=>[$oldTopic]];
  $this->postJson($this->path('copy'),$copy)->assertOk()->assertJsonPath('copied',1);
  $this->postJson($this->path('copy'),$copy)->assertOk()->assertJsonPath('skipped',1);
  $this->assertDatabaseHas('topic',['name'=>'Old topic','session_id'=>22,'status'=>0]);
  $week=CarbonImmutable::now()->startOfWeek()->format('Y-m-d');
  $w=$this->getJson($this->path('week',['date'=>$week]))->assertOk()->json();
  $slot=collect($w['days'])->firstWhere('day','Monday')['slots'][0];
  $choices=$this->getJson($this->path('choices',['assignment'=>$course['assignment_ref'],'course'=>$course['course_ref']]))->assertOk()->assertJsonCount(3,'lessons')->json();
  $plan=['confirmed'=>true,'session_ref'=>$session,'period_ref'=>$slot['ref'],'lesson_ref'=>$l,'topic_ref'=>$t,'date'=>$slot['date'],'time_from'=>'09:00','time_to'=>'10:00','sub_topic'=>'Elements','teaching_method'=>'Discussion','general_objectives'=>'Learn elements','previous_knowledge'=>'Matter','comprehensive_questions'=>'What is an element?','presentation'=>'Presentation','lacture_youtube_url'=>'https://www.youtube.com/watch?v=test'];
  $p=$this->post($this->path('plan'),$plan+['attachment'=>UploadedFile::fake()->create('notes.pdf',10,'application/pdf')],['Accept'=>'application/json'])->assertOk()->json('ref');
  $this->getJson($this->path('plan',['ref'=>$p]))->assertOk()->assertJsonPath('sub_topic','Elements')->assertJsonMissingPath('id');
  $this->get($this->path('download',['ref'=>$p,'kind'=>'attachment']))->assertOk();
  $reports='/api/reports/lessons/';
  $filters=['class'=>$course['class_ref'],'section'=>$course['section_ref'],'group'=>$course['group_ref']];
  $statusQuery=http_build_query($filters);
  $status=$this->getJson($reports.'syllabus-status?'.$statusQuery)->assertOk()->assertJsonPath('summary.0.value',33.3);
  $this->assertTrue(collect($status->json('rows'))->contains(fn($row)=>$row['Topic']==='Elements'&&$row['Status']==='Completed'));
  $planQuery=http_build_query($filters+['course'=>$course['course_ref']]);
  $this->getJson($reports.'subject-lesson?'.$planQuery)->assertOk()->assertJsonPath('rows.0.Sub topic','Elements');
  $this->getJson($reports.'plan-detail?ref='.rawurlencode($p))->assertOk()->assertJsonPath('fields.Teaching method','Discussion')->assertJsonPath('attachment',true);
  $this->get($reports.'plan-download?ref='.rawurlencode($p).'&kind=attachment')->assertOk();
  $this->get($reports.'syllabus-status/export/xlsx?'.$statusQuery)->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  $this->get($reports.'subject-lesson/export/pdf?'.$planQuery)->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->getJson($reports.'plan-detail?ref=1')->assertNotFound();
  $this->postJson($this->path('plan'),$plan)->assertUnprocessable();
  $this->postJson($this->path('plan',['ref'=>$p]),['presentation'=>'Updated']+$plan)->assertOk();
  $this->deleteJson($this->path('topics',['ref'=>$t]),['confirmed'=>true,'session_ref'=>$session])->assertUnprocessable();
  $this->postJson($this->path('comments',['ref'=>$p]),['confirmed'=>true,'message'=>'Teacher comment'])->assertOk();
  $this->getJson($this->path('comments',['ref'=>$p]))->assertOk()->assertJsonPath('rows.0.message','Teacher comment');
  $this->get($this->path('export/status/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
  $this->getJson($this->path('plan',['ref'=>'1']))->assertNotFound();
  DB::table('permission_student')->where('short_code','lesson_plan')->update(['student'=>1,'parent'=>1]);
  DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
  foreach(['student'=>3,'parent'=>4] as $role=>$id){DB::table('portal_users')->insert(['id'=>$id,'user_id'=>1,'username'=>$role,'role'=>$role,'is_active'=>'yes']);$u=new User;$u->portal_user_id=$id;$u->email=$role.'@example.test';$u->password=Hash::make($this->secret);$u->name=$role;$u->save();}
  $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
  $this->getJson($this->path('week',['date'=>$week]))->assertOk();$this->getJson($this->path('plan',['ref'=>$p]))->assertOk();
  $this->getJson($reports.'syllabus-status?'.$statusQuery)->assertForbidden();
  $this->postJson($this->path('comments',['ref'=>$p]),['confirmed'=>true,'message'=>'Student comment'])->assertOk();
  $this->postJson($this->path('plan',['ref'=>$p]),$plan)->assertForbidden();
  $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('parent','parent')->assertOk());
  $this->getJson($this->path('status'))->assertOk();$this->getJson($this->path('comments',['ref'=>$p]))->assertOk()->assertJsonPath('can_add',false);
  $this->postJson($this->path('comments',['ref'=>$p]),['confirmed'=>true,'message'=>'Parent comment'])->assertForbidden();
 }
}

