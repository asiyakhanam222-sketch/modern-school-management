<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\CarbonImmutable;
class OnlineExaminationTest extends SchoolTestCase
{
    private function path(string $path,array $query=[]):string{return '/api/online-exams/'.$path.($query?'?'.http_build_query($query):'');}
    public function test_online_exam_lists_are_paginated_and_do_not_query_each_exam():void
    {
        $this->admin();$this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $now=CarbonImmutable::now('UTC');
        for($i=1;$i<=26;$i++){
            DB::table('onlineexam')->insert([
                'session_id'=>22,'exam'=>'QA exam '.$i,'attempt'=>1,'duration'=>'00:30:00',
                'is_active'=>$i===26?1:0,'exam_from'=>$now->addDay()->format('Y-m-d H:i:s'),
                'exam_to'=>$now->addDay()->addHour()->format('Y-m-d H:i:s'),
                'publish_exam_notification'=>0,'publish_result_notification'=>0,
            ]);
        }
        DB::table('onlineexam')->insert(['session_id'=>21,'exam'=>'Other session','is_active'=>0]);
        DB::enableQueryLog();DB::flushQueryLog();
        $this->getJson($this->path('exams'))->assertOk()->assertJsonPath('total',26)
            ->assertJsonPath('last_page',2)->assertJsonCount(20,'rows')->assertJsonPath('rows.0.status','Upcoming');
        $queries=DB::getQueryLog();
        $zoneQueries=array_filter($queries,fn($query)=>str_contains(strtolower($query['query']),'sch_settings')&&str_contains(strtolower($query['query']),'timezone'));
        $this->assertLessThanOrEqual(2,count($zoneQueries),'Timezone lookups must not grow with exam count.');
        DB::flushQueryLog();
        $this->getJson($this->path('exams',['status'=>'Draft','page'=>99]))->assertOk()->assertJsonPath('total',25)
            ->assertJsonPath('page',2)->assertJsonCount(5,'rows')->assertJsonPath('rows.0.status','Draft');
        $zoneQueries=array_filter(DB::getQueryLog(),fn($query)=>str_contains(strtolower($query['query']),'sch_settings')&&str_contains(strtolower($query['query']),'timezone'));
        $this->assertLessThanOrEqual(2,count($zoneQueries));
        DB::disableQueryLog();
        $this->getJson($this->path('exams',['status'=>'Upcoming']))->assertOk()->assertJsonPath('total',1)
            ->assertJsonPath('rows.0.exam','QA exam 26');
    }

    public function test_online_exam_admin_and_portal_workflow():void{
        $this->admin();$this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert(['id'=>1,'firstname'=>'Student','admission_no'=>'ADM01','is_active'=>'yes','parent_id'=>4]);
        DB::table('student_session')->insert(['id'=>1,'student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
        DB::table('subjects')->insert(['id'=>1,'name'=>'Science']);
        $choices=$this->getJson($this->path('questions'))->assertOk()->json();
        $payload=['confirmed'=>true,'class_ref'=>$choices['classes'][0]['ref'],'section_ref'=>$choices['pairs'][0]['section_ref'],'subject_ref'=>$choices['subjects'][0]['ref'],'question'=>'What is water?','question_type'=>'singlechoice','level'=>'low','options'=>['opt_a'=>'H2O','opt_b'=>'CO2'],'correct'=>'opt_a','word_limit'=>-1];
        $q=$this->postJson($this->path('questions'),$payload)->assertOk()->json('ref');
        $this->postJson($this->path('questions'),['correct'=>'opt_c']+$payload)->assertUnprocessable();
        $d=$this->postJson($this->path('questions'),['question'=>'Explain briefly','question_type'=>'descriptive','word_limit'=>100,'correct'=>null]+$payload)->assertOk()->json('ref');
        $csv=\Illuminate\Http\UploadedFile::fake()->createWithContent('questions.csv',"type,level,question,opt_a,opt_b,opt_c,opt_d,opt_e,correct\ntrue_false,high,Is water a compound?,,,,,,true\nmultichoice,medium,Pick both,A,B,,,,\"[\"\"opt_a\"\",\"\"opt_b\"\"]\"\n");
        $this->post($this->path('questions/import'),['file'=>$csv,'confirmed'=>true,'class_ref'=>$payload['class_ref'],'section_ref'=>$payload['section_ref'],'subject_ref'=>$payload['subject_ref']],['Accept'=>'application/json'])->assertOk()->assertJsonPath('count',2);
        $list=$this->getJson($this->path('exams'))->assertOk()->json();
        $session=$list['session_ref'];$now=CarbonImmutable::parse($list['local_now']);
        $exam=['session_ref'=>$session,'confirmed'=>true,'exam'=>'Science Exam','description'=>'Quiz','attempt'=>2,'exam_from'=>$now->subHour()->format('Y-m-d\TH:i'),'exam_to'=>$now->addHour()->format('Y-m-d\TH:i'),'duration'=>'00:30','passing_percentage'=>40,'answer_word_count'=>100,'is_quiz'=>true,'is_active'=>false,'publish_result'=>false,'is_marks_display'=>true,'is_neg_marking'=>true,'is_random_question'=>false];
        $ref=$this->postJson($this->path('exams'),$exam)->assertOk()->json('ref');$this->getJson($this->path('exams',['status'=>'Draft']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.questions',0)->assertJsonPath('rows.0.students',0)->assertJsonPath('rows.0.attempted',0);$this->getJson($this->path('exam-questions',['exam'=>$ref]))->assertOk()->assertJsonCount(4,'available');
        foreach([$q,$d] as $question)$this->postJson($this->path('exam-questions',['exam'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'question_ref'=>$question,'marks'=>5,'neg_marks'=>1])->assertOk();
        $this->deleteJson($this->path('questions',['ref'=>$q]),['confirmed'=>true])->assertUnprocessable();
        $this->get($this->path('export/paper/pdf',['exam'=>$ref]))->assertOk()->assertHeader('Content-Type','application/pdf');
        $student=$this->getJson($this->path('assignments',['exam'=>$ref]))->assertOk()->json('rows.0.ref');
        $this->postJson($this->path('assignments',['exam'=>$ref]),['confirmed'=>true,'session_ref'=>$session,'students'=>[$student],'assign'=>true])->assertOk();
        $this->patchJson($this->path('exams',['ref'=>$ref]),['is_active'=>true]+$exam)->assertOk();$this->getJson($this->path('exams',['status'=>'Ongoing']))->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.questions',2)->assertJsonPath('rows.0.students',1)->assertJsonPath('rows.0.attempted',0);$this->getJson($this->path('exams',['status'=>'Draft']))->assertOk()->assertJsonPath('total',0);
        $this->get($this->path('export/assignments/xlsx',['exam'=>$ref]))->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get($this->path('export/questions/pdf'))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($this->path('exam-questions',['exam'=>'1']))->assertNotFound();
        DB::table('permission_student')->where('short_code','online_examination')->update(['student'=>1,'parent'=>1]);
        DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
        foreach(['student'=>3,'parent'=>4] as $portal=>$id){
            DB::table('portal_users')->insert(['id'=>$id,'user_id'=>1,'username'=>$portal,'role'=>$portal,'is_active'=>'yes']);
            $u=new User;$u->portal_user_id=$id;$u->email=$portal.'@example.test';$u->password=Hash::make($this->secret);$u->name=$portal;$u->save();
        }
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
        $reg=$this->getJson($this->path('portal'))->assertOk()->assertJsonPath('rows.0.can_take',true)->json('rows.0.registration_ref');
        $attempt=$this->postJson($this->path('portal/start',['registration'=>$reg]),['confirmed'=>true])->assertOk()->assertJsonMissingPath('questions.0.correct')->json();
        $this->postJson($this->path('portal/start',['registration'=>$reg]),['confirmed'=>true])->assertOk();$this->assertDatabaseCount('onlineexam_attempts',1);
        $answers=[$attempt['questions'][0]['ref']=>'opt_a',$attempt['questions'][1]['ref']=>'Water is a compound.'];
        $this->postJson($this->path('portal/save',['ref'=>$attempt['ref']]),['answers'=>$answers])->assertOk()->assertJsonPath('status','in_progress');
        $this->postJson($this->path('portal/submit',['ref'=>$attempt['ref']]),['confirmed'=>true,'answers'=>$answers])->assertOk()->assertJsonPath('status','submitted')->assertJsonMissingPath('questions.0.correct');
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login()->assertOk());
        $this->getJson($this->path('exams'))->assertOk()->assertJsonPath('rows.0.attempted',1);$review=$this->getJson($this->path('review',['exam'=>$ref,'ref'=>$attempt['ref']]))->assertOk()->json();
        $this->patchJson($this->path('grade',['exam'=>$ref,'ref'=>$attempt['ref'],'question'=>$review['questions'][1]['ref']]),['confirmed'=>true,'marks'=>4,'remark'=>'Good'])->assertOk()->assertJsonPath('status','graded')->assertJsonPath('score',9);
        $report='/api/reports/online-exams/';
        $criteria=http_build_query(['exam'=>$ref,'class'=>$payload['class_ref'],'section'=>$payload['section_ref']]);
        $result=$this->getJson($report.'online-result?'.$criteria)->assertOk()->assertJsonPath('rows.0.Total attempts',1)->assertJsonPath('rows.0.Remaining attempts',1)->assertJsonPath('rows.0.Exam submitted','Yes');
        $detail=$this->getJson($report.'detail?ref='.rawurlencode($result->json('rows.0._ref')))->assertOk()->assertJsonCount(1,'attempts')->assertJsonPath('attempts.0.questions.0.Answer','opt_a');
        $this->getJson($report.'online-rank?'.$criteria)->assertOk()->assertJsonPath('rows.0.Scored marks',9)->assertJsonPath('rows.0.Correct answers',1);
        $this->getJson($report.'online-attempt')->assertOk()->assertJsonPath('rows.0.Attempts',1);
        $this->getJson($report.'online-exams')->assertOk()->assertJsonPath('rows.0.Exam','Science Exam')->assertJsonPath('rows.0.Total students',1);
        $this->get($report.'online-result/export/pdf?'.$criteria)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($report.'online-rank/export/xlsx?'.$criteria)->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->getJson($report.'detail?ref=1')->assertNotFound();
        DB::table('students')->insert(['id'=>2,'firstname'=>'Imported','admission_no'=>'LEGACY01','is_active'=>'yes']);
        DB::table('student_session')->insert(['id'=>2,'student_id'=>2,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
        $existing=(array)DB::table('onlineexam_students')->first();
        $originalRegistration=$existing['id'];unset($existing['id']);
        $legacyRegistration=DB::table('onlineexam_students')->insertGetId(array_replace($existing,['student_session_id'=>2,'is_attempted'=>1]));
        foreach(DB::table('onlineexam_student_results')->where('onlineexam_student_id',$originalRegistration)->get() as $answer){
            $copy=(array)$answer;unset($copy['id']);$copy['onlineexam_student_id']=$legacyRegistration;
            DB::table('onlineexam_student_results')->insert($copy);
        }
        $legacyReport=$this->getJson($report.'online-result?'.$criteria.'&q=LEGACY01')->assertOk()->assertJsonPath('rows.0.Admission no','LEGACY01');
        $this->getJson($report.'detail?ref='.rawurlencode($legacyReport->json('rows.0._ref')))->assertOk()->assertJsonPath('attempts.0.status','Imported legacy result')->assertJsonPath('attempts.0.score',9);
        $this->getJson($report.'online-rank?'.$criteria.'&q=LEGACY01')->assertOk()->assertJsonPath('rows.0.Scored marks',9);
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('student','student')->assertOk());
        $second=$this->postJson($this->path('portal/start',['registration'=>$reg]),['confirmed'=>true])->assertOk()->json();
        $this->postJson($this->path('portal/save',['ref'=>$second['ref']]),['answers'=>[$second['questions'][0]['ref']=>'opt_b']])->assertOk();
        $this->travel(31)->minutes();
        $this->postJson($this->path('portal/submit',['ref'=>$second['ref']]),['confirmed'=>true,'answers'=>[$second['questions'][0]['ref']=>'opt_a']])->assertOk()->assertJsonPath('status','graded')->assertJsonPath('questions.0.answer','opt_b')->assertJsonPath('score',0);
        $this->postJson($this->path('portal/start',['registration'=>$reg]),['confirmed'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('onlineexam_attempts',2);
        $this->travelBack();
        $this->carry($this->postJson('/api/logout')->assertOk());$this->carry($this->login('parent','parent')->assertOk());
        $this->postJson($this->path('portal/start',['registration'=>$reg]),['confirmed'=>true])->assertForbidden();
        $this->getJson($this->path('portal/attempt',['ref'=>$attempt['ref']]))->assertOk()->assertJsonPath('score',9);
    }
}




