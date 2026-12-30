<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;

class StudentAdmissionCompletionTest extends SchoolTestCase
{
    public function test_automatic_admission_multi_class_and_csv_import_are_dynamic_atomic(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id'=>1,'class'=>'Five'],['id'=>2,'class'=>'Six']]);
        DB::table('sections')->insert([['id'=>1,'section'=>'A'],['id'=>2,'section'=>'B']]);
        DB::table('class_sections')->insert([['id'=>1,'class_id'=>1,'section_id'=>1],['id'=>2,'class_id'=>2,'section_id'=>2]]);
        DB::table('sch_settings')->updateOrInsert(['id'=>1],['adm_auto_insert'=>1,'adm_prefix'=>'QA-','adm_start_from'=>'007','adm_no_digit'=>3,'student_form_multi_class'=>'enabled']);
        $this->getJson('/api/students/options')->assertOk()->assertJsonPath('auto_admission',true)->assertJsonPath('multi_class_enabled',true);
        $first = $this->postJson('/api/students',['session_id'=>22,'class_section_id'=>1,'firstname'=>'Multi learner','additional_pair_ids'=>[2]])->assertCreated()->json('id');
        $this->assertDatabaseHas('students',['id'=>$first,'admission_no'=>'QA-007']);
        $this->assertDatabaseHas('student_session',['student_id'=>$first,'class_id'=>1,'section_id'=>1]);
        $secondary=DB::table('student_session')->where('student_id',$first)->where('class_id',2)->value('id');
        $this->getJson('/api/students/'.$first.'?enrollment_id='.$secondary)->assertOk()->assertJsonPath('enrollment_id',$secondary)->assertJsonPath('class','Six');
        $this->getJson('/api/students?class_id=2')->assertJsonPath('records.total',1);
        $this->getJson('/api/student-information/multi-class?student_id='.$first)->assertJsonPath('total',1)->assertJsonCount(2,'rows.0.enrollments');
        $this->postJson('/api/students',['session_id'=>22,'class_section_id'=>1,'firstname'=>'Duplicate class','additional_pair_ids'=>[1]])->assertUnprocessable();
        $this->assertDatabaseMissing('students',['firstname'=>'Duplicate class']);
        $this->get('/api/students/import/template')->assertOk();
        $csv=UploadedFile::fake()->createWithContent('students.csv',"firstname,roll_no,dob\nFirst import,ROLL-1,2014-01-05\nSecond import,ROLL-2,2015-02-04\n");
        $this->post('/api/students/import',['session_id'=>22,'class_section_id'=>1,'confirmation'=>'IMPORT','file'=>$csv],['Accept'=>'application/json'])->assertCreated()->assertJsonPath('count',2);
        $this->assertDatabaseHas('students',['firstname'=>'First import','admission_no'=>'QA-008','roll_no'=>'ROLL-1']);
        $this->assertDatabaseHas('students',['firstname'=>'Second import','admission_no'=>'QA-009']);
        $invalid=UploadedFile::fake()->createWithContent('students.csv',"firstname,admission_no\nWill roll back,MANUAL-1\nDuplicate,QA-007\n");
        $this->post('/api/students/import',['session_id'=>22,'class_section_id'=>1,'confirmation'=>'IMPORT','file'=>$invalid],['Accept'=>'application/json'])->assertUnprocessable();
        $this->assertDatabaseMissing('students',['admission_no'=>'MANUAL-1']);
        $this->getJson('/api/students?search=ROLL-2')->assertJsonPath('records.total',1);
        DB::table('students')->where('id',$first)->update(['is_active'=>'no']);
        $this->getJson('/api/students/'.$first)->assertNotFound();
        $this->getJson('/api/students/'.$first.'?state=disabled&enrollment_id='.$secondary)->assertOk()->assertJsonPath('is_active','no');
    }
}