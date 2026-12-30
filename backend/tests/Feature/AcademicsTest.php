<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
use App\Policies\AcademicPolicy;
class AcademicsTest extends SchoolTestCase {
 private const ROOT='/api/academics/';
 private function start():void{
 $this->admin();
 $this->carry($this->login()->assertOk());
 $this->postJson(self::ROOT.'sessions/22/activate')->assertOk()->assertJsonPath('current',22);
 }
 private function add(string $key,array $data):int{
 $id=$this->postJson(self::ROOT.$key,$data)->assertCreated()->json('id');
 $this->getJson(self::ROOT.$key.'/'.$id)->assertOk()->assertJsonPath('data.id',$id);
 return $id;
 }
 private function pair(string $label):int{
 $section=$this->add('sections',['section'=>$label]);
 $class=$this->add('classes',['class'=>$label,'section_ids'=>[$section]]);
 return DB::table('class_sections')->where('class_id',$class)->value('id');
 }
 private function teacher():int{
 $copy=(array)DB::table('staff')->first();
 unset($copy['id']);$copy['employee_id']=bin2hex(random_bytes(5));
 $id=DB::table('staff')->insertGetId($copy);
 DB::table('staff_roles')->insert(['role_id'=>2,'staff_id'=>$id]);
 return $id;
 }
 public function test_session_permissions_and_catalog():void{
 $this->getJson(self::ROOT.'classes')->assertUnauthorized();
 $this->start();
 foreach(array_keys(AcademicPolicy::MODULES) as $key){
 $this->getJson(self::ROOT.$key.'/options')->assertOk();
 if($key!=='promotions')$this->getJson(self::ROOT.$key)->assertOk()->assertJsonStructure(['data','meta'=>['total']]);
 }
 $id=$this->add('sessions',['session'=>'2032-33']);
 $this->postJson(self::ROOT.'sessions',['session'=>'2032-33'])->assertUnprocessable();
 $this->patchJson(self::ROOT.'sessions/'.$id,['session'=>'2033-34'])->assertOk();
 $this->postJson(self::ROOT.'context',['session_id'=>$id])->assertOk()->assertJsonPath('current',$id)->assertJsonPath('default',22);
 $this->deleteJson(self::ROOT.'sessions/'.$id)->assertUnprocessable();
 $this->postJson(self::ROOT.'context',['session_id'=>null])->assertOk();
 $this->deleteJson(self::ROOT.'sessions/'.$id)->assertOk();
 $this->getJson(self::ROOT.'sessions?per_page=2&direction=desc&q=202')->assertJsonCount(2,'data');
 DB::table('staff_roles')->update(['role_id'=>2]);
 $this->getJson(self::ROOT.'classes')->assertOk();
 $this->postJson(self::ROOT.'classes',[])->assertForbidden();
 $this->getJson(self::ROOT.'sessions')->assertForbidden();
 $this->getJson(self::ROOT.'promotions')->assertForbidden();
 }
 public function test_classes_groups_and_history():void{
 $this->start();
 $pair=$this->pair('Six');
 $section=$this->add('sections',['section'=>'North']);
 $class=DB::table('class_sections')->value('class_id');
 $assignment=['class_id'=>$class,'section_id'=>$section];
 $b=$this->add('class-sections',$assignment);
 $this->postJson(self::ROOT.'class-sections',$assignment)->assertUnprocessable();
 $this->patchJson(self::ROOT.'sections/'.$section,['section'=>'South'])->assertOk();
 $this->patchJson(self::ROOT.'classes/'.$class,['class'=>'Seventh','section_ids'=>[1,$section]])->assertOk();
 $subject=['name'=>'Physics','type'=>'theory','code'=>'PHY'];
 $sub=$this->add('subjects',$subject);
 $this->postJson(self::ROOT.'subjects',array_replace($subject,['name'=>'Lab']))->assertUnprocessable();
 $this->postJson(self::ROOT.'subjects',array_replace($subject,['type'=>'other']))->assertUnprocessable();
 $group=['name'=>'Science','subject_ids'=>[$sub],'class_section_ids'=>[$pair]];
 $gid=$this->add('subject-groups',$group);
 $this->postJson(self::ROOT.'subject-groups',array_replace($group,['name'=>'Other']))->assertUnprocessable();
 $g=$this->add('group-assignments',['subject_group_id'=>$gid,'class_section_id'=>$b]);
 $this->deleteJson(self::ROOT.'group-assignments/'.$g)->assertOk();
 $this->deleteJson(self::ROOT.'class-sections/'.$b)->assertOk();
 $this->deleteJson(self::ROOT.'sections/'.$section)->assertOk();
 $this->deleteJson(self::ROOT.'subjects/'.$sub)->assertUnprocessable();
 $this->patchJson(self::ROOT.'subject-groups/'.$gid,$group+['description'=>'Updated'])->assertOk();
 $this->deleteJson(self::ROOT.'subject-groups/'.$gid)->assertOk();
 $this->deleteJson(self::ROOT.'subjects/'.$sub)->assertOk();
 DB::table('feemasters')->insert(['class_id'=>$class]);
 DB::table('students')->insert(['id'=>82]);
 $this->deleteJson(self::ROOT.'classes/'.$class)->assertUnprocessable();
 $this->assertDatabaseHas('class_sections',['id'=>$pair]);
 $this->assertDatabaseHas('students',['id'=>82]);
 $this->assertDatabaseCount('feemasters',1);
 }
 private function period(string $label,int $teacher):array{
 $pair=$this->pair($label);
 $subject=$this->add('subjects',['name'=>$label,'type'=>'practical']);
 $group=$this->add('subject-groups',['name'=>$label,'subject_ids'=>[$subject],'class_section_ids'=>[$pair]]);
 return ['class_section_id'=>$pair,'staff_id'=>$teacher,'day'=>'Monday','start_time'=>'08:00','end_time'=>'09:00','room_no'=>$label,'subject_group_subject_id'=>DB::table('subject_group_subjects')->where('subject_group_id',$group)->value('id')];
 }
 public function test_schedule_assignments_conflicts_and_cutoffs():void{
 $this->start();
 $t=$this->teacher();$second=$this->teacher();
 $a=$this->period('East',$t);$b=$this->period('West',$t);
 $id=$this->add('timetable',$a);
 $this->postJson(self::ROOT.'timetable',$b)->assertUnprocessable()->assertJsonValidationErrors('start_time');
 $this->postJson(self::ROOT.'timetable',array_replace($b,['subject_group_subject_id'=>$a['subject_group_subject_id']]))->assertUnprocessable();
 $this->postJson(self::ROOT.'timetable',array_replace($b,['staff_id'=>$second,'room_no'=>'East']))->assertUnprocessable();
 $this->postJson(self::ROOT.'timetable',array_replace($a,['staff_id'=>$second,'room_no'=>'West']))->assertUnprocessable();
 $this->postJson(self::ROOT.'timetable',array_replace($b,['end_time'=>'07:30']))->assertUnprocessable();
 $b['start_time']='09:00';$b['end_time']='10:00';
 $this->postJson(self::ROOT.'timetable/batch',['rows'=>[$b,$b]])->assertUnprocessable();
 $this->assertDatabaseCount('subject_timetable',1);
 $this->postJson(self::ROOT.'timetable/batch',['rows'=>[$b]])->assertOk();
 $this->getJson(self::ROOT.'teacher-timetable?staff_id='.$t)->assertJsonCount(2,'data');
 $this->patchJson(self::ROOT.'timetable/'.$id,array_replace($a,['day'=>'Tuesday']))->assertOk();
 $cut=['class_section_id'=>$a['class_section_id'],'time'=>'08:00'];
 $tid=$this->add('timings',$cut);
 $this->postJson(self::ROOT.'timings',$cut)->assertUnprocessable();
 $this->postJson(self::ROOT.'timings/batch',['rows'=>[['id'=>$tid,'class_section_id'=>$a['class_section_id'],'time'=>'08:30']]])->assertOk();
 $this->deleteJson(self::ROOT.'timings/'.$tid)->assertOk();
 $link=['class_section_id'=>$a['class_section_id'],'staff_ids'=>[$t,$second]];
 $cid=$this->add('class-teachers',$link);
 $this->postJson(self::ROOT.'class-teachers',$link)->assertUnprocessable();
 $this->deleteJson(self::ROOT.'class-teachers/'.$cid)->assertOk();
 DB::table('student_subject_attendances')->insert(['subject_timetable_id'=>$id]);
 $this->deleteJson(self::ROOT.'timetable/'.$id)->assertUnprocessable();
 $this->postJson(self::ROOT.'context',['session_id'=>23])->assertOk();
 $this->getJson(self::ROOT.'timetable/'.$id)->assertNotFound();
 $this->getJson(self::ROOT.'subject-groups')->assertJsonCount(0,'data');
 }
 public function test_promotion_is_atomic_and_preserves_finances():void{
 $this->start();
 $a=$this->pair('A');$b=$this->pair('B');$decisions=[];
 foreach(['pass','repeat','leave'] as $i=>$outcome){
 DB::table('students')->insert(['id'=>$i+1,'is_active'=>'yes']);
 $id=DB::table('student_session')->insertGetId(['student_id'=>$i+1,'session_id'=>22,'class_id'=>1,'section_id'=>1,'is_leave'=>0,'is_alumni'=>0,'transport_fees'=>'275.55','fees_discount'=>'5.50']);
 $decisions[]=['enrollment_id'=>$id,'outcome'=>$outcome];
 }
 $payload=['class_section_id'=>$a,'target_class_section_id'=>$b,'target_session_id'=>23,'decisions'=>$decisions];
 $this->getJson(self::ROOT.'promotions?pair_id='.$a.'&target_session_id=23')->assertJsonCount(3,'data');
 $this->postJson(self::ROOT.'promotions',array_replace($payload,['target_session_id'=>22]))->assertUnprocessable();
 $this->postJson(self::ROOT.'promotions',$payload)->assertCreated()->assertJsonPath('pass',1);
 $this->postJson(self::ROOT.'promotions',$payload)->assertUnprocessable();
 $this->assertDatabaseHas('student_session',['student_id'=>1,'session_id'=>23,'class_id'=>2]);
 $this->assertDatabaseHas('student_session',['student_id'=>2,'session_id'=>23,'class_id'=>1]);
 $this->assertDatabaseHas('student_session',['student_id'=>3,'session_id'=>22,'is_alumni'=>1,'is_leave'=>1]);
 $this->assertDatabaseHas('student_session',['student_id'=>1,'session_id'=>22,'transport_fees'=>'275.55','fees_discount'=>'5.50']);
 $this->deleteJson(self::ROOT.'classes/1')->assertUnprocessable();
 $this->deleteJson(self::ROOT.'sections/1')->assertUnprocessable();
 $this->assertDatabaseCount('student_session',5);
 $this->assertDatabaseCount('students',3);
 }
 public function test_student_assignments_and_restrictive_keys():void{
 $this->start();
 $pair=$this->pair('Alpha');$other=$this->pair('Beta');
 $sub=$this->add('subjects',['name'=>'Science','type'=>'theory']);
 $group=$this->add('subject-groups',['name'=>'Study','subject_ids'=>[$sub],'class_section_ids'=>[$pair]]);
 foreach([1,2,3] as $id){
 $c=$id===3?2:1;
 DB::table('students')->insert(['id'=>$id,'firstname'=>'Test','gender'=>'Male','rte'=>'Yes','is_active'=>'yes']);
 DB::table('student_session')->insert(['id'=>$id,'student_id'=>$id,'class_id'=>$c,'section_id'=>$c,'session_id'=>22,'is_leave'=>0,'is_alumni'=>0]);
 }
 $path=self::ROOT.'subject-groups/'.$group.'/students';
 $this->getJson($path.'?rte=Yes&gender=Male')->assertOk()->assertJsonCount(2,'students.data');
 $changes=['session_id'=>22,'changes'=>[['id'=>1,'assigned'=>true],['id'=>2,'assigned'=>true]]];
 $this->postJson($path,$changes)->assertOk();
 $this->postJson($path,$changes)->assertOk();
 $this->assertDatabaseCount('student_subject_groups',2);
 $this->postJson($path,['session_id'=>22,'changes'=>[['id'=>3,'assigned'=>true]]])->assertUnprocessable();
 $this->postJson($path,['session_id'=>22,'changes'=>[['id'=>1,'assigned'=>false]]])->assertOk();
 $this->assertDatabaseHas('student_subject_groups',['student_session_id'=>2]);
 $this->deleteJson(self::ROOT.'subject-groups/'.$group)->assertUnprocessable();
 $this->assertDatabaseCount('student_session',3);
 $this->assertCount(2, DB::select('PRAGMA foreign_key_list(student_subject_groups)'));
 $this->assertSame(1, DB::select('PRAGMA index_list(student_subject_groups)')[0]->unique);
 }
}