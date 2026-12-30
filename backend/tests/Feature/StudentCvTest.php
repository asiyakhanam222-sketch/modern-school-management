<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\{DB,Hash};
use App\Models\User;

class StudentCvTest extends SchoolTestCase
{
    private function path(string $path,array $params=[]):string{return '/api/student-cv/'.$path.($params?'?'.http_build_query($params):'');}
    public function test_cv_build_settings_and_download():void
    {
        $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert([['id'=>1,'firstname'=>'QA','lastname'=>'Student','admission_no'=>'QA1','is_active'=>'yes','father_name'=>'Parent','email'=>'qa@example.test','adhar_no'=>'PRIVATE-ID'],['id'=>2,'firstname'=>'Other','lastname'=>'Student','admission_no'=>'QA2','is_active'=>'yes','father_name'=>'Other parent','email'=>'other@example.test','adhar_no'=>'OTHER-ID']]);
        DB::table('student_session')->insert([['student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],['student_id'=>2,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]]);
        $o=$this->getJson($this->path('students'))->assertOk()->assertJsonPath('total',0)->json('options');
        $filters=['class'=>$o['classes'][0]['ref'],'pair'=>$o['sections'][0]['ref']];
        $r=$this->getJson($this->path('students',$filters+['q'=>'QA1']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.name','QA Student')->assertJsonMissingPath('rows.0.id')->json('rows.0.ref');
        $other=$this->getJson($this->path('students',$filters+['mode'=>'download','q'=>'QA2']))->assertOk()->assertJsonPath('total',1)->json('rows.0.ref');
        $p=['ref'=>$r];
        $this->getJson($this->path('detail',['ref'=>'1']))->assertNotFound();
        $this->getJson($this->path('detail',$p))->assertOk()->assertJsonPath('student.name','QA Student')->assertJsonCount(4,'groups')->assertJsonMissingPath('student.id');
        $groups=['work'=>['institute'=>'School','designation'=>'Volunteer','year'=>'2026','location'=>'Campus','detail'=>'Library assistant'],'education'=>['course'=>'Class Five','university'=>'School','education_year'=>'2026','education_detail'=>'Academic award'],'skills'=>['skill_category'=>'Technology','skill_detail'=>'Coding'],'references'=>['name'=>'Teacher','relation'=>'Mentor','age'=>'35','profession'=>'Teacher','contact'=>'example@test.invalid']];
        foreach($groups as $kind=>$fields){
            $this->postJson($this->path($kind,$p),$fields)->assertUnprocessable();
            $row=$this->postJson($this->path($kind,$p),['confirmed'=>true]+$fields)->assertOk()->json('ref');
            $this->getJson($this->path('detail',$p))->assertOk()->assertJsonCount(1,'groups.'.$kind.'.rows')->assertJsonMissingPath('groups.'.$kind.'.rows.0.id');
            $field=array_key_first($fields);
            $this->postJson($this->path($kind,$p+['row'=>$row]),['confirmed'=>true,$field=>'Updated']+$fields)->assertOk();
            $this->getJson($this->path('detail',$p))->assertOk()->assertJsonPath('groups.'.$kind.'.rows.0.'.$field,'Updated');
            $this->postJson($this->path($kind,['ref'=>$other,'row'=>$row]),['confirmed'=>true]+$fields)->assertNotFound();
            $this->deleteJson($this->path($kind,$p+['row'=>$row]),['confirmed'=>true])->assertOk();
            $this->getJson($this->path('detail',$p))->assertOk()->assertJsonCount(0,'groups.'.$kind.'.rows');
            $this->postJson($this->path($kind,$p),['confirmed'=>true]+$fields)->assertOk();
        }
        $this->postJson($this->path('other',$p),['confirmed'=>true,'designation'=>'Student volunteer','about'=>'Active learner'])->assertOk();
        $this->getJson($this->path('detail',$p))->assertOk()->assertJsonPath('other.about','Active learner');
        $this->getJson($this->path('settings'))->assertOk()->assertJsonCount(5,'groups');
        $this->postJson($this->path('settings'),['confirmed'=>true,'kind'=>'fields','key'=>'student_email','enabled'=>true])->assertOk();
        $this->assertDatabaseHas('resume_settings_fields',['name'=>'student_email','status'=>1]);
        $this->postJson($this->path('settings'),['confirmed'=>true,'kind'=>'groups','key'=>'technical_skills','enabled'=>false])->assertOk();
        $this->assertDatabaseHas('resume_additional_fields_settings',['name'=>'technical_skills','status'=>0]);
        $this->postJson($this->path('settings'),['confirmed'=>true,'kind'=>'fields','key'=>'unknown','enabled'=>true])->assertUnprocessable();
        $this->get($this->path('download',$p))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($this->path('portal-status'))->assertOk()->assertJsonPath('enabled',false);
        $this->get($this->path('portal-download'))->assertForbidden();
        DB::table('sch_settings')->updateOrInsert(['id'=>1],['name'=>'QA School','session_id'=>22,'student_panel_login'=>1,'student_resume_download'=>0]);
        DB::table('portal_users')->insert(['id'=>3,'user_id'=>1,'username'=>'student','role'=>'student','is_active'=>'yes']);
        $u=new User;$u->portal_user_id=3;$u->email='student@example.test';$u->password=Hash::make($this->secret);$u->name='student';$u->save();
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
        $this->getJson($this->path('portal-status'))->assertOk()->assertJsonPath('enabled',false);
        $this->get($this->path('portal-download'))->assertForbidden();
        DB::table('sch_settings')->update(['student_resume_download'=>1]);
        $this->getJson($this->path('portal-status'))->assertOk()->assertJsonPath('enabled',true);
        $this->get($this->path('portal-download',['ref'=>$other]))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($this->path('detail',$p))->assertForbidden();
        $this->getJson($this->path('settings'))->assertForbidden();
        $this->get($this->path('download',['ref'=>$other]))->assertForbidden();
    }
}


