<?php
namespace Tests\Feature;

use Database\Seeders\AttendanceTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AttendanceWorkspaceTest extends SchoolTestCase
{
    private function setupRoster():array
    {
        $this->admin();$this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $this->seed(AttendanceTypeSeeder::class);
        DB::table('classes')->insert([['id'=>1,'class'=>'Five'],['id'=>2,'class'=>'Six']]);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert([['id'=>1,'class_id'=>1,'section_id'=>1],['id'=>2,'class_id'=>2,'section_id'=>1]]);
        DB::table('students')->insert([['id'=>1,'firstname'=>'One','admission_no'=>'A01','roll_no'=>'10','is_active'=>'yes'],['id'=>2,'firstname'=>'Two','admission_no'=>'A02','roll_no'=>'11','is_active'=>'yes'],['id'=>3,'firstname'=>'Other','admission_no'=>'A03','roll_no'=>'12','is_active'=>'yes']]);
        DB::table('student_session')->insert([['id'=>1,'student_id'=>1,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],['id'=>2,'student_id'=>2,'class_id'=>1,'section_id'=>1,'session_id'=>22,'is_leave'=>0],['id'=>3,'student_id'=>3,'class_id'=>2,'section_id'=>1,'session_id'=>22,'is_leave'=>0]]);
        DB::table('student_attendence_schedules')->insert(['class_section_id'=>1,'attendence_type_id'=>1,'entry_time_from'=>'08:00:00','entry_time_to'=>'14:00:00','is_active'=>1]);
        $data=$this->getJson('/api/students/attendance')->assertOk()->json();
        return $data;
    }

    public function test_roster_date_report_bulk_times_source_and_encrypted_references():void
    {
        $d=$this->setupRoster();$base='/api/students/attendance';$pair=$d['pairs'][0]['ref'];$other=$d['pairs'][1]['ref'];$date=$d['today'];$suffix='?pair='.rawurlencode($pair).'&date='.$date;
        $r=$this->getJson($base.$suffix)->assertOk()->assertJsonCount(2,'rows')->assertJsonMissingPath('rows.0.id')->json();
        $present=collect($r['types'])->firstWhere('type','Present')['ref'];$absent=collect($r['types'])->firstWhere('type','Absent')['ref'];
        $this->assertSame('08:00',$r['schedules'][$present]['in_time']);
        $this->getJson('/api/attendance/date'.$suffix)->assertOk()->assertJsonCount(0,'rows');
        $rows=[['ref'=>$r['rows'][0]['ref'],'revision'=>null,'status_ref'=>$present,'in_time'=>'08:00','out_time'=>'14:00','remark'=>'On time'],['ref'=>$r['rows'][1]['ref'],'revision'=>null,'status_ref'=>$absent,'in_time'=>'08:00','out_time'=>'14:00']];
        $bad=$rows;$bad[1]['status_ref']=$present;$bad[1]['out_time']='07:00';
        $this->postJson($base.'/bulk'.$suffix,['session_ref'=>$r['session_ref'],'confirmed'=>true,'rows'=>$bad])->assertUnprocessable();
        $this->assertDatabaseCount('student_attendences',0);
        $this->postJson($base.'/bulk'.$suffix,['session_ref'=>$r['session_ref'],'confirmed'=>true,'rows'=>$rows])->assertOk()->assertJsonPath('count',2);
        $this->assertDatabaseHas('student_attendences',['student_session_id'=>1,'in_time'=>'08:00:00','out_time'=>'14:00:00','remark'=>'On time']);
        $this->assertDatabaseHas('student_attendences',['student_session_id'=>2,'in_time'=>null,'out_time'=>null,'attendence_type_id'=>4]);
        $this->postJson($base.'/bulk'.$suffix,['session_ref'=>$r['session_ref'],'confirmed'=>true,'rows'=>$rows])->assertConflict();
        $this->getJson($base.'?pair=1&date='.$date)->assertNotFound();
        $this->getJson($base.'?pair='.rawurlencode($other).'&date='.$date)->assertOk()->assertJsonCount(1,'rows');
        DB::table('student_attendences')->where('student_session_id',1)->update(['qrcode_attendance'=>1,'biometric_attendence'=>0]);
        $next=$this->getJson($base.$suffix)->assertOk()->assertJsonPath('rows.0.source','QR code / Barcode')->json();
        $this->postJson($base.$suffix.'&ref='.rawurlencode($next['rows'][0]['ref']),['session_ref'=>$next['session_ref'],'confirmed'=>true,'revision'=>$next['rows'][0]['revision'],'status_ref'=>$next['rows'][0]['status_ref'],'remark'=>'Checked','in_time'=>'08:01','out_time'=>'14:01'])->assertOk();
        $this->assertDatabaseHas('student_attendences',['student_session_id'=>1,'qrcode_attendance'=>1,'remark'=>'Checked']);
        $this->getJson('/api/attendance/date'.$suffix)->assertOk()->assertJsonCount(2,'rows')->assertJsonPath('rows.0.note',null)->assertJsonPath('rows.0.remark','Checked')->assertJsonPath('rows.0.can_edit',false);
        $this->get('/api/attendance/date/export/pdf'.$suffix)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get('/api/attendance/date/export/xlsx'.$suffix)->assertOk()->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        DB::table('student_attendences')->insert(['student_session_id'=>1,'date'=>$date,'attendence_type_id'=>4,'remark'=>'Duplicate fixture']);
        $this->getJson($base.$suffix)->assertJsonPath('rows.0.duplicate',true)->assertJsonPath('rows.0.can_edit',false);
    }

    public function test_leave_crud_attachment_decision_and_read_only_permissions():void
    {
        $d=$this->setupRoster();Storage::fake('local');
        $leave='/api/attendance/leave';
        $options=$this->getJson($leave)->assertOk()->assertJsonCount(3,'students')->assertJsonPath('total',0)->json();
        $student=$options['students'][0];$date=$options['today'];
        $body=['session_ref'=>$options['session_ref'],'confirmed'=>true,'student_ref'=>$student['ref'],'pair_ref'=>$student['pair_ref'],'apply_date'=>$date,'from_date'=>$date,'to_date'=>$date,'reason'=>'Test leave','status'=>0];
        $ref=$this->post($leave,$body+['document'=>UploadedFile::fake()->createWithContent('leave.pdf',"%PDF-1.4\n%%EOF")])->assertCreated()->json('ref');
        $this->postJson($leave,$body)->assertUnprocessable();
        $list=$this->getJson($leave.'?status=0')->assertOk()->assertJsonPath('total',1)->assertJsonPath('rows.0.has_document',true)->assertJsonMissingPath('rows.0.id')->json();
        $row=$list['rows'][0];$this->get($leave.'/attachment?ref='.rawurlencode($ref))->assertOk()->assertHeader('Content-Type','application/pdf');
        $path=$leave.'?ref='.rawurlencode($ref);
        $this->patchJson($path,['revision'=>$row['revision'],'status'=>1]+$body)->assertOk();
        $this->assertDatabaseHas('student_applyleave',['status'=>1,'approve_date'=>$date]);
        $this->assertDatabaseCount('student_attendences',0);
        $this->patchJson($path,['revision'=>$row['revision'],'status'=>2]+$body)->assertConflict();
        $latest=$this->getJson($leave.'?status=1')->assertJsonPath('rows.0.status_label','Approved')->json('rows.0');
        $this->get($leave.'/export/pdf?status=1')->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->deleteJson($path,['session_ref'=>$options['session_ref'],'revision'=>$latest['revision'],'confirmed'=>true])->assertOk();
        $this->assertDatabaseCount('student_applyleave',0);
        $this->getJson($leave.'/attachment?ref=1')->assertNotFound();
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $perm=DB::table('permission_category')->where('short_code','attendance_by_date')->value('id');
        DB::table('roles_permissions')->where('role_id',2)->where('perm_cat_id',$perm)->update(['can_view'=>1]);
        DB::table('sch_settings')->update(['class_teacher'=>'no']);
        $this->getJson('/api/attendance/date')->assertOk();
        $this->getJson('/api/students/attendance')->assertForbidden();
        $this->getJson($leave)->assertForbidden();
    }
}
