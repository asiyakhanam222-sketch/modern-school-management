<?php
namespace Tests\Feature;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
class StudentWorkspaceReferenceTest extends SchoolTestCase{
 private function ref(string $kind,int $id):string{
  return $this->postJson('/api/student-workspace/references',['references'=>[['kind'=>$kind,'id'=>$id]]])->assertOk()->json('references.0.ref');
 }
 public function test_query_reference_routes_preserve_existing_student_workflows():void{
  Storage::fake('local');$this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();$p='/api/student-workspace/';
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
  $this->getJson($p.'options')->assertOk();$pair=$this->ref('pair',1);$class=$this->ref('class',1);$session=$this->ref('session',22);
  $this->getJson($p.'students?pair=1')->assertNotFound();$this->getJson($p.'students?pair_ref='.$pair.'&class_id_ref='.$class)->assertOk();
  $s=$this->postJson($p.'students',['session_id'=>22,'firstname'=>'Test','admission_no'=>'REF-QA','class_section_id'=>1])->assertCreated()->json('id');
  $data=$this->getJson($p.'students?pair_ref='.$pair)->assertOk()->json('records.data.0');$en=$data['enrollment_id'];$student=$this->ref('student',$s);$enr=$this->ref('enrollment',$en);
  $this->getJson($p.'record?ref='.$student.'&enrollment_id_ref='.$enr)->assertOk()->assertJsonPath('firstname','Test');
  $this->getJson($p.'record?ref=1')->assertNotFound();$this->getJson($p.'record?ref='.$enr)->assertNotFound();
  $this->patchJson($p.'record?ref='.$student,['session_id'=>22,'firstname'=>'Updated','admission_no'=>'REF-QA'])->assertOk();
  $this->getJson($p.'family?ref='.$student)->assertOk();
  $this->getJson($p.'custom-fields?ref='.$student)->assertOk();
  $this->getJson($p.'campus?ref='.$student.'&enrollment='.$enr)->assertOk();
  $this->getJson($p.'fee-assignment?ref='.$student.'&enrollment='.$enr.'&session_id_ref='.$session)->assertOk();
  $this->getJson($p.'profile?ref='.$student.'&enrollment='.$enr.'&session_id_ref='.$session)->assertOk();
  $this->post($p.'profile-record?'.http_build_query(['ref'=>$student,'enrollment'=>$enr,'kind'=>'documents']),['session_id'=>22,'title'=>'Test file','file'=>UploadedFile::fake()->create('document.pdf',2,'application/pdf')],['Accept'=>'application/json'])->assertCreated();
  $doc=DB::table('student_doc')->where('student_id',$s)->value('id');$d=$this->ref('document',$doc);
  $this->get($p.'profile-record?'.http_build_query(['ref'=>$student,'enrollment'=>$enr,'kind'=>'documents','item'=>$d,'session_id_ref'=>$session]))->assertOk();
  $this->deleteJson($p.'profile-record?'.http_build_query(['ref'=>$student,'enrollment'=>$enr,'kind'=>'documents','item'=>$d]),['session_id'=>22])->assertOk();
  foreach(['disabled','multi-class','bulk-delete'] as $mode)$this->getJson($p.'lifecycle?mode='.$mode.'&pair_ref='.$pair)->assertOk();
  foreach(['categories','houses','disable-reasons'] as $mode)$this->getJson($p.'master?kind='.$mode)->assertOk();
  $this->postJson($p.'master?kind=categories',['category'=>'QA Category'])->assertCreated();$category=DB::table('categories')->where('category','QA Category')->value('id');$cat=$this->ref('categories',$category);
  $this->patchJson($p.'master?kind=categories&ref='.$cat,['category'=>'QA Category Updated'])->assertOk();
  $this->deleteJson($p.'master?kind=categories&ref='.$cat,[])->assertOk();
  $this->getJson($p.'applications?pair_ref='.$pair)->assertOk();
  DB::table('sch_settings')->update(['online_admission_payment'=>'no']);
  $app=DB::table('online_admissions')->insertGetId(['reference_no'=>'QA-ONLINE-REF','firstname'=>'Applicant','dob'=>'2014-01-02','gender'=>'Female','class_section_id'=>1,'is_enroll'=>0,'form_status'=>1,'paid_status'=>0]);
  $application=$this->ref('application',$app);
  $this->getJson($p.'application?ref='.$application)->assertOk()->assertJsonPath('firstname','Applicant');
  $this->getJson($p.'application?ref='.$student)->assertNotFound();
  $this->getJson($p.'application-custom-fields?ref='.$application)->assertOk();
  $this->postJson($p.'application-enroll?ref='.$application,['session_id'=>22,'class_section_id'=>1,'admission_no'=>'ENROLLED-QA'])->assertCreated();
  $this->assertDatabaseHas('students',['admission_no'=>'ENROLLED-QA','firstname'=>'Applicant']);
  $this->postJson($p.'references',['references'=>[['kind'=>'student','id'=>99999]]])->assertNotFound();
  $this->postJson($p.'references',['references'=>[['kind'=>'unknown','id'=>1]]])->assertNotFound();
 }
}
