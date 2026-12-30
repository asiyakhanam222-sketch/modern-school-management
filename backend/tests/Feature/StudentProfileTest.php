<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudentProfileTest extends SchoolTestCase
{
    public function test_profile_subtabs_records_documents_timeline_and_scope(): void
    {
        Storage::fake('local');
        $this->getJson('/api/students/1/profile/1?session_id=22')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id'=>1, 'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1, 'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1, 'class_id'=>1, 'section_id'=>1]);
        $input = ['session_id'=>22, 'firstname'=>'Student', 'admission_no'=>'PR-1', 'class_section_id'=>1];
        $student = $this->postJson('/api/students', $input)->assertCreated()->json('id');
        $other = $this->postJson('/api/students', ['admission_no'=>'PR-2'] + $input)->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id',$student)->value('id');
        $otherEnrollment = DB::table('student_session')->where('student_id',$other)->value('id');
        $base = '/api/students/'.$student.'/profile/'.$enrollment;
        $query = '?session_id=22';
        $this->getJson($base.$query)->assertOk()->assertJsonPath('student.admission_no','PR-1')->assertJsonPath('permissions.timeline', true)->assertJsonMissingPath('details');
        $this->getJson($base.$query.'&tab=print')->assertOk()->assertJsonPath('student.admission_no','PR-1')->assertJsonCount(35,'details');
        $this->getJson('/api/students/'.$student.'/profile/'.$otherEnrollment.$query)->assertNotFound();
        $this->getJson($base.'?session_id=99999')->assertConflict();

        DB::table('attendence_type')->insert(['id'=>100,'type'=>'Present']);
        DB::table('student_attendences')->insert(['student_session_id'=>$enrollment,'date'=>'2026-01-05','attendence_type_id'=>100,'remark'=>'On time']);
        DB::table('student_attendences')->insert(['student_session_id'=>$otherEnrollment,'date'=>'2026-01-06','attendence_type_id'=>100,'remark'=>'Other child']);
        $this->getJson($base.$query.'&tab=attendance')->assertOk()->assertJsonCount(1,'daily')->assertJsonPath('daily.0.remark','On time')->assertJsonPath('totals.Present',1);

        DB::table('exam_groups')->insert(['id'=>100,'name'=>'Midterm group','exam_type'=>'basic_system']);
        DB::table('exam_group_class_batch_exams')->insert(['id'=>100,'exam_group_id'=>100,'exam'=>'Midterm','session_id'=>22,'passing_percentage'=>'40.00']);
        DB::table('exam_group_class_batch_exam_students')->insert(['id'=>100,'exam_group_class_batch_exam_id'=>100,'student_session_id'=>$enrollment,'student_id'=>$student,'roll_no'=>9]);
        DB::table('subjects')->insert(['id'=>100,'name'=>'Math']);
        DB::table('exam_group_class_batch_exam_subjects')->insert(['id'=>100,'exam_group_class_batch_exams_id'=>100,'subject_id'=>100,'max_marks'=>'100.00','min_marks'=>'40.00']);
        DB::table('exam_group_exam_results')->insert(['exam_group_class_batch_exam_student_id'=>100,'exam_group_class_batch_exam_subject_id'=>100,'get_marks'=>'90.00','attendence'=>'present']);
        $this->getJson($base.$query.'&tab=exams')->assertOk()->assertJsonPath('rows.0.result','Pass')->assertJsonPath('rows.0.papers.0.subject','Math')->assertJsonPath('rows.0.percentage',90);

        DB::table('fee_groups')->insert(['id'=>100,'name'=>'Tuition']);
        DB::table('feetype')->insert(['id'=>100,'type'=>'Term']);
        DB::table('fee_groups_feetype')->insert(['id'=>100,'fee_session_group_id'=>100,'fee_groups_id'=>100,'feetype_id'=>100,'session_id'=>22,'amount'=>'450.00']);
        DB::table('student_fees_master')->insert(['id'=>100,'student_session_id'=>$enrollment,'fee_session_group_id'=>100,'amount'=>'0.00','is_system'=>0]);
        DB::table('student_fees_deposite')->insert(['student_fees_master_id'=>100,'fee_groups_feetype_id'=>100,
            'amount_detail'=>json_encode((object) [1=>['date'=>'2026-01-05','amount'=>'100.00','amount_discount'=>'25.00','amount_fine'=>'2.00'],'2'=>['date'=>'2026-01-05','amount'=>'0.00','voided_at'=>'2026-01-06']])]);
        $this->getJson($base.$query.'&tab=fees')->assertOk()->assertJsonPath('totals.balance','325.00')->assertJsonPath('totals.fine','2.00')->assertJsonCount(2,'receipts');
        $pay = ['session'=>22,'master'=>100,'line'=>100,'revision'=>3,'mode'=>'Cash','amount'=>'20.00','fine'=>'0.00'];
        $this->getJson($base.$query.'&tab=fees')->assertJsonPath('rows.0.payment.revision',3);
        $this->postJson('/api/students/'.$other.'/profile/'.$otherEnrollment.'/collect',$pay)->assertNotFound();
        $this->postJson($base.'/collect',$pay)->assertCreated()->assertJsonPath('receipt','1/3');
        $this->postJson($base.'/collect',$pay)->assertUnprocessable();
        $this->getJson($base.$query.'&tab=fees')->assertJsonPath('totals.balance','305.00')->assertJsonCount(3,'receipts');

        $doc = $this->post($base.'/documents',['session_id'=>22,'title'=>'Certificate','file'=>UploadedFile::fake()->create('certificate.pdf',12,'application/pdf')],['Accept'=>'application/json'])->assertCreated()->json('id');
        $this->getJson($base.$query.'&tab=documents')->assertOk()->assertJsonPath('rows.0.title','Certificate')->assertJsonPath('rows.0.attachment',true);
        $this->get($base.'/documents/'.$doc.'/download'.$query)->assertOk();
        $this->get('/api/students/'.$other.'/profile/'.$otherEnrollment.'/documents/'.$doc.'/download'.$query)->assertNotFound();
        $this->patchJson($base.'/documents/'.$doc,['session_id'=>22,'title'=>'Revised title'])->assertOk();
        $this->getJson($base.$query.'&tab=documents')->assertJsonPath('rows.0.title','Revised title');
        $this->deleteJson($base.'/documents/'.$doc,['session_id'=>22])->assertOk();
        $this->assertDatabaseMissing('student_doc',['id'=>$doc]);

        $timeline = $this->post($base.'/timeline',['session_id'=>22,'title'=>'Award','description'=>'Math award','date'=>'2026-01-05','visible'=>'1','file'=>UploadedFile::fake()->create('award.pdf',12,'application/pdf')],['Accept'=>'application/json'])->assertCreated()->json('id');
        $this->getJson($base.$query.'&tab=timeline')->assertOk()->assertJsonPath('rows.0.visible',true)->assertJsonPath('rows.0.attachment',true);
        $this->get($base.'/timeline/'.$timeline.'/download'.$query)->assertOk();
        $this->patchJson($base.'/timeline/'.$timeline,['session_id'=>22,'title'=>'Private note','description'=>'Review','date'=>'2026-01-06','visible'=>false])->assertOk();
        $this->getJson($base.$query.'&tab=timeline')->assertJsonPath('rows.0.title','Private note')->assertJsonPath('rows.0.visible',false);
        $this->deleteJson($base.'/timeline/'.$timeline,['session_id'=>22])->assertOk();
        $this->assertDatabaseMissing('student_timeline',['id'=>$timeline]);

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($base.$query)->assertForbidden();
    }
}