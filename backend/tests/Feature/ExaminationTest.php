<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class ExaminationTest extends SchoolTestCase
{
    private function setupExam(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert(['id'=>1,'firstname'=>'Student','admission_no'=>'ADM01','is_active'=>'yes']);
        DB::table('student_session')->insert(['id'=>1,'student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0]);
        DB::table('subjects')->insert([['id'=>1,'name'=>'Science'],['id'=>2,'name'=>'Maths']]);
    }

    public function test_original_examination_workflow_uses_opaque_search_references(): void
    {
        $this->setupExam();
        $base='/api/exams/';
        $session=$this->getJson($base.'groups')->assertOk()->json('session_ref');
        $post=fn($key,$row)=>$this->postJson($base.$key,$row+['session_ref'=>$session]);
        $group=$post('groups',['name'=>'Final','exam_type'=>'school_grade_system','description'=>'Annual exams'])->assertCreated()->json('ref');
        $this->assertIsString($group);
        $exam=$post('exams',['group_ref'=>$group,'exam'=>'Spring','date_from'=>'2026-01-01','date_to'=>'2026-01-05','passing_percentage'=>35,'description'=>'First term','is_active'=>1,'is_publish'=>1,'use_exam_roll_no'=>1])->assertCreated()->json('ref');
        $post('exams',['exam_group_id'=>1,'exam'=>'Bad','date_from'=>'2026-01-01','date_to'=>'2026-01-05','passing_percentage'=>35])->assertUnprocessable();
        $candidates=$this->getJson($base.'candidates')->assertOk()->json();
        $student=array_key_first($candidates['choices']['students']);
        $candidate=$post('candidates',['student_ref'=>$student,'exam_ref'=>$exam,'roll_no'=>12,'teacher_remark'=>'Well done'])->assertCreated()->json('ref');
        $papers=$this->getJson($base.'papers?exam='.rawurlencode($exam))->assertOk()->json();
        $subjects=array_keys($papers['choices']['subjects']);
        $paper=['exam_ref'=>$exam,'subject_ref'=>$subjects[0],'date_from'=>'2026-01-02','time_from'=>'09:00','room_no'=>'3','duration'=>60,'max_marks'=>50,'min_marks'=>20,'credit_hours'=>2];
        $first=$post('papers',$paper)->assertCreated()->json('ref');
        $post('papers',['subject_ref'=>$subjects[1]]+$paper)->assertUnprocessable();
        $second=$post('papers',['subject_ref'=>$subjects[1],'time_from'=>'11:00']+$paper)->assertCreated()->json('ref');
        $grade=['exam_type'=>'school_grade_system','name'=>'A','mark_from'=>100,'mark_upto'=>80,'point'=>4,'description'=>'Excellent'];
        $post('grades',$grade)->assertCreated();
        $post('grades',['name'=>'B','mark_from'=>85,'mark_upto'=>70]+$grade)->assertUnprocessable();
        $post('divisions',['name'=>'First','percentage_from'=>75,'percentage_to'=>100])->assertCreated();
        $post('divisions',['name'=>'Overlap','percentage_from'=>80,'percentage_to'=>90])->assertUnprocessable();
        $mark=['candidate_ref'=>$candidate,'paper_ref'=>$first,'get_marks'=>42,'attendence'=>'present'];
        $post('marks',['get_marks'=>52]+$mark)->assertUnprocessable();
        $markRef=$post('marks',$mark)->assertCreated()->json('ref');
        $this->getJson($base.'results?exam='.rawurlencode($exam))->assertOk()->assertJsonPath('rows.0.Result','Pending');
        $sheet=$this->getJson($base.'mark-entry-sheet?paper='.rawurlencode($second))->assertOk()->assertJsonCount(1,'rows');
        $this->postJson($base.'bulk-marks?paper='.rawurlencode($second),['session_ref'=>$session,'marks'=>[['candidate_ref'=>$sheet->json('rows.0.candidate_ref'),'get_marks'=>42,'attendence'=>'present']]])->assertOk();
        $this->getJson($base.'marksheets?exam='.rawurlencode($exam))->assertOk()->assertJsonPath('rows.0.Grade','A')->assertJsonPath('rows.0.Division','First')->assertJsonPath('rows.0.Result','Pass')->assertJsonMissingPath('rows.0._student');
        $this->postJson($base.'rank?exam='.rawurlencode($exam),['session_ref'=>$session,'confirmed'=>true])->assertOk();
        $this->getJson($base.'results?exam='.rawurlencode($exam))->assertJsonPath('rows.0.Rank',1);
        $rank = '/api/reports/examination-rank';
        $options = $this->getJson($rank)->assertOk()->assertJsonPath('total', 0)->json('options');
        $query = http_build_query([
            'session' => $session,
            'group' => $group,
            'exam' => $exam,
            'class' => $options['class'][0]['ref'],
            'section' => $options['section'][0]['ref'],
        ]);
        $report = $this->getJson($rank.'?'.$query)->assertOk()
            ->assertJsonPath('rows.0.Rank', 1)
            ->assertJsonPath('rows.0.Admission no', 'ADM01')
            ->assertJsonPath('rows.0.Percentage', 84)
            ->assertJsonPath('rows.0.Result', 'Pass')
            ->assertJsonMissingPath('rows.0._student');
        $this->assertCount(9, $report->json('headers'));
        $this->get($rank.'/export/pdf?'.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($rank.'/export/xlsx?'.$query)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->getJson($rank.'?session=1')->assertNotFound();
        $this->patchJson($base.'marks?ref='.rawurlencode($markRef),['session_ref'=>$session,'get_marks'=>0,'attendence'=>'absent']+$mark)->assertOk();
        $this->getJson($base.'results?exam='.rawurlencode($exam))->assertJsonPath('rows.0.Result','Fail')->assertJsonPath('rows.0.Rank',null);
        $this->get($base.'export/results/pdf?exam='.rawurlencode($exam))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get($base.'export/results/xlsx?exam='.rawurlencode($exam))->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get($base.'export/papers/pdf?exam='.rawurlencode($exam))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->getJson($base.'admitcards?exam='.rawurlencode($exam))->assertOk()->assertJsonMissingPath('rows.0.Marks')->assertJsonMissingPath('rows.0._details.0.marks');
        foreach(['groups','exams','grades','papers','marks','candidates','divisions'] as $key){
            $this->getJson($base.$key)->assertOk()->assertJsonMissingPath('rows.0.id');
        }
        $this->deleteJson($base.'papers?ref='.rawurlencode($first),['session_ref'=>$session,'confirmed'=>true])->assertUnprocessable();
        $this->patchJson($base.'marks?ref=1',['session_ref'=>$session]+$mark)->assertNotFound();
        $this->patchJson($base.'marks/1',['session_ref'=>$session]+$mark)->assertNotFound();
        $this->patchJson($base.'marks?ref='.rawurlencode($group),['session_ref'=>$session]+$mark)->assertNotFound();

        $admit=$post('templates/admitcard',['template'=>'Admit design','is_name'=>1,'is_active'=>1,'is_roll_no'=>1])->assertCreated()->json('ref');
        $marksheet=$post('templates/marksheet',['template'=>'Marks design','is_name'=>1,'is_division'=>1,'is_rank'=>1])->assertCreated()->json('ref');
        $this->getJson($base.'templates/admitcard')->assertOk()->assertJsonPath('rows.0.template','Admit design')->assertJsonMissingPath('rows.0.id');
        $this->get($base.'templates/admitcard/preview?ref='.rawurlencode($admit))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->postJson($base.'print/admitcard?exam='.rawurlencode($exam).'&template='.rawurlencode($admit),['session_ref'=>$session,'candidates'=>[$candidate]])->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->postJson($base.'print/marksheet?exam='.rawurlencode($exam).'&template='.rawurlencode($marksheet),['session_ref'=>$session,'candidates'=>[$candidate]])->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->patchJson($base.'templates/admitcard?ref='.rawurlencode($admit),['template'=>'Updated card','is_active'=>1])->assertOk();
        $this->deleteJson($base.'templates/admitcard?ref='.rawurlencode($admit),['confirmed'=>true])->assertOk();
        $this->getJson($base.'templates/admitcard')->assertJsonPath('total',0);
    }

    public function test_linked_exams_csv_preview_and_gpa(): void
    {
        $this->setupExam();
        $base='/api/exams/';
        $session=$this->getJson($base.'groups')->assertOk()->json('session_ref');
        $post=fn($key,$row)=>$this->postJson($base.$key,$row+['session_ref'=>$session]);
        $group=$post('groups',['name'=>'GPA term','exam_type'=>'gpa'])->assertCreated()->json('ref');
        $g1=$post('exams',['group_ref'=>$group,'exam'=>'First','date_from'=>'2026-02-01','date_to'=>'2026-02-03','passing_percentage'=>35])->assertCreated()->json('ref');
        $g2=$post('exams',['group_ref'=>$group,'exam'=>'Second','date_from'=>'2026-03-01','date_to'=>'2026-03-03','passing_percentage'=>35])->assertCreated()->json('ref');
        $student=array_key_first($this->getJson($base.'candidates')->assertOk()->json('choices.students'));
        $subject=array_key_first($this->getJson($base.'papers')->assertOk()->json('choices.subjects'));
        $this->postJson($base.'bulk-candidates?exam='.rawurlencode($g1),['session_ref'=>$session,'students'=>[$student]])->assertOk()->assertJsonPath('count',1);
        $this->postJson($base.'bulk-candidates?exam='.rawurlencode($g2),['session_ref'=>$session,'students'=>[$student]])->assertOk()->assertJsonPath('count',1);
        $p=['subject_ref'=>$subject,'date_from'=>'2026-02-02','time_from'=>'09:00','room_no'=>'3','duration'=>60,'max_marks'=>100,'min_marks'=>35,'credit_hours'=>3];
        $p1=$post('papers',['exam_ref'=>$g1]+$p)->assertCreated()->json('ref');
        $p2=$post('papers',['exam_ref'=>$g2,'date_from'=>'2026-03-02']+$p)->assertCreated()->json('ref');
        $post('grades',['exam_type'=>'gpa','name'=>'A','mark_from'=>100,'mark_upto'=>80,'point'=>4])->assertCreated();
        $post('grades',['exam_type'=>'gpa','name'=>'B','mark_from'=>79.99,'mark_upto'=>60,'point'=>3])->assertCreated();
        $this->patchJson($base.'connections?group='.rawurlencode($group),['session_ref'=>$session,'confirmed'=>true,'weights'=>[['exam_ref'=>$g1,'weight'=>40],['exam_ref'=>$g2,'weight'=>50]]])->assertUnprocessable();
        $this->patchJson($base.'connections?group='.rawurlencode($group),['session_ref'=>$session,'confirmed'=>true,'weights'=>[['exam_ref'=>$g1,'weight'=>40],['exam_ref'=>$g2,'weight'=>60]]])->assertOk()->assertJsonCount(2,'rows');
        $this->post($base.'import-marks?paper='.rawurlencode($p1),['file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('marks.csv',"adm_no,status,marks,note\nADM01,1,80,Good\n")])->assertOk()->assertJsonPath('imported',1)->assertJsonPath('rows.0.get_marks','80');
        $this->assertDatabaseCount('exam_group_exam_results',0);
        $this->post($base.'import-marks?paper='.rawurlencode($p1),['file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('marks.csv',"adm_no,status,marks,note\nADM01,0,80,Wrong\n")])->assertUnprocessable();
        foreach([[$p1,80],[$p2,70]] as [$paper,$score]){
            $candidate=$this->getJson($base.'mark-entry-sheet?paper='.rawurlencode($paper))->assertOk()->json('rows.0.candidate_ref');
            $this->postJson($base.'bulk-marks?paper='.rawurlencode($paper),['session_ref'=>$session,'marks'=>[['candidate_ref'=>$candidate,'get_marks'=>$score,'attendence'=>'present']]])->assertOk();
        }
        $this->getJson($base.'results?exam='.rawurlencode($g1))->assertOk()->assertJsonPath('rows.0.Linked %',74)->assertJsonPath('rows.0.GPA',4);
        $this->getJson($base.'results?exam='.rawurlencode($g2))->assertOk()->assertJsonPath('rows.0.GPA',3);
    }
}
