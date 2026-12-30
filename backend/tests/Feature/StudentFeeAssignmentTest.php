<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class StudentFeeAssignmentTest extends SchoolTestCase
{
    public function test_student_fee_assignment_respects_enrollment_session_and_ledger_history(): void
    {
        $base = '/api/student-information/fee-assignment';
        $this->getJson($base.'/options?session_id=22')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $section = $this->postJson('/api/academics/sections', ['section' => 'A'])->assertCreated()->json('id');
        $this->postJson('/api/academics/classes', ['class' => 'Five', 'section_ids' => [$section]])->assertCreated();
        $student = $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Synthetic child', 'admission_no' => 'FA-1', 'class_section_id' => 1])->assertCreated()->json('id');
        $other = $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Other child', 'admission_no' => 'FA-2', 'class_section_id' => 1])->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id', $student)->value('id');
        $url = $base.'/'.$student.'/'.$enrollment;

        $group = $this->postJson('/api/finance/groups', ['name' => 'Annual', '_session' => 22])->assertCreated()->json('id');
        $group2 = $this->postJson('/api/finance/groups', ['name' => 'Books', '_session' => 22])->assertCreated()->json('id');
        $type = $this->postJson('/api/finance/types', ['type' => 'Tuition', 'code'=>'TU', '_session'=>22])->assertCreated()->json('id');
        $line = $this->postJson('/api/finance/structures', ['fee_groups_id'=>$group,'feetype_id'=>$type,'amount'=>'125.50','due_date'=>'2026-01-01','_session'=>22])->assertCreated()->json('id');
        $this->postJson('/api/finance/structures', ['fee_groups_id'=>$group2,'feetype_id'=>$type,'amount'=>'30.00','due_date'=>'2026-01-01','_session'=>22])->assertCreated();
        $groupId = DB::table('fee_session_groups')->where('fee_groups_id', $group)->value('id');
        $group2Id = DB::table('fee_session_groups')->where('fee_groups_id', $group2)->value('id');
        $discount = $this->postJson('/api/finance/discounts', ['name'=>'Merit','code'=>'MR','type'=>'fix','amount'=>'5.00',
            'discount_limit'=>1,'expire_date'=>today()->addDay()->toDateString(),'_session'=>22])->assertCreated()->json('id');
        $discount2 = $this->postJson('/api/finance/discounts', ['name'=>'Other','code'=>'OTH','type'=>'percentage','percentage'=>5,
            'discount_limit'=>1,'expire_date'=>today()->addDay()->toDateString(),'_session'=>22])->assertCreated()->json('id');
        $expired = $this->postJson('/api/finance/discounts', ['name'=>'Expired','code'=>'EXP','type'=>'fix','amount'=>'2.00',
            'discount_limit'=>1,'expire_date'=>today()->subDay()->toDateString(),'_session'=>22])->assertCreated()->json('id');

        $this->getJson($base.'/options?session_id=22')->assertOk()->assertJsonCount(2,'groups')->assertJsonPath('groups.0.amount','125.50')
            ->assertJsonPath('groups.0.lines.0.type','Tuition')->assertJsonCount(2,'discounts');
        $this->getJson($base.'/options?session_id=999')->assertUnprocessable();
        $this->getJson($base.'/'.$other.'/'.$enrollment.'?session_id=22')->assertNotFound();
        $revision = $this->getJson($url.'?session_id=22')->assertOk()->json('revision');
        $input = ['session_id'=>22, 'revision'=>$revision, 'fee_group_ids'=>[$groupId], 'fee_discount_ids'=>[$discount]];
        $this->patchJson($url,['fee_discount_ids'=>[$expired]]+$input)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_master',0);
        $this->patchJson($url,['fee_group_ids'=>[$groupId,$groupId]]+$input)->assertUnprocessable();
        $this->patchJson($url,$input)->assertOk();
        $this->patchJson($url,$input)->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_master',1);
        $this->assertDatabaseCount('student_fees_discounts',1);
        $this->assertDatabaseCount('student_fees_deposite',0);

        $revision = $this->getJson($url.'?session_id=22')->assertJsonPath('groups.0.selected',true)->json('revision');
        $input = ['session_id'=>22, 'revision'=>$revision, 'fee_group_ids'=>[$groupId,$group2Id], 'fee_discount_ids'=>[$discount,$discount2]];
        $this->patchJson($url,$input)->assertOk();
        $this->assertDatabaseCount('student_fees_master',2);
        $this->assertDatabaseCount('student_fees_discounts',2);
        $master = DB::table('student_fees_master')->where('fee_session_group_id',$groupId)->value('id');
        $offer = DB::table('student_fees_discounts')->where('fees_discount_id',$discount)->value('id');
        $this->getJson('/api/finance/dues')->assertJsonPath('totals.Outstanding','155.50');
        $this->postJson('/api/finance/collect',['master'=>$master,'line'=>$line,'mode'=>'Cash','session'=>22,'amount'=>'10.00','revision'=>0,'discount'=>$offer])->assertCreated();
        $current = $this->getJson($url.'?session_id=22')->assertJsonPath('groups.0.locked',true)->assertJsonPath('discounts.0.locked',true)->json('revision');
        $this->patchJson($url,['session_id'=>22,'revision'=>$current,'fee_group_ids'=>[$group2Id],'fee_discount_ids'=>[$discount2]])->assertUnprocessable();
        $this->patchJson($url,['session_id'=>22,'revision'=>$current,'fee_group_ids'=>[$groupId],'fee_discount_ids'=>[]])->assertUnprocessable();
        $this->assertDatabaseCount('student_fees_master',2); // rollback the group removal if discount removal is blocked
        $this->patchJson($url,['session_id'=>22,'revision'=>$current,'fee_group_ids'=>[$groupId],'fee_discount_ids'=>[$discount]])->assertOk();
        $this->assertDatabaseCount('student_fees_master',1);
        $this->assertDatabaseCount('student_fees_discounts',1);
        $this->assertDatabaseCount('student_fees_deposite',1);
        $this->assertDatabaseCount('student_applied_discounts',1);


        // Real multipart Student Admission saves the selected groups/discounts
        // with the newly created enrollment, or rolls back all writes on failure.
        $admission = ['session_id'=>22,'admission_no'=>'FA-ADM','firstname'=>'Admission test','class_section_id'=>1,
            'student_fee_assignment'=>'1','fee_group_ids'=>[$groupId,$group2Id],'fee_discount_ids'=>[$discount,$discount2]];
        $studentsBefore = DB::table('students')->count();
        $enrollmentsBefore = DB::table('student_session')->count();
        $this->post('/api/students',['fee_discount_ids'=>[$expired]]+$admission,['Accept'=>'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('students',$studentsBefore);
        $this->assertDatabaseCount('student_session',$enrollmentsBefore);
        $this->assertDatabaseCount('student_fees_master',1);
        $admitted = $this->post('/api/students',$admission,['Accept'=>'application/json'])->assertCreated()->json('id');
        $newEnrollment = DB::table('student_session')->where('student_id',$admitted)->value('id');
        $this->assertDatabaseHas('student_fees_master',['student_session_id'=>$newEnrollment,'fee_session_group_id'=>$groupId]);
        $this->assertDatabaseHas('student_fees_master',['student_session_id'=>$newEnrollment,'fee_session_group_id'=>$group2Id]);
        $this->assertDatabaseHas('student_fees_discounts',['student_session_id'=>$newEnrollment,'fees_discount_id'=>$discount]);
        $this->assertDatabaseHas('student_fees_discounts',['student_session_id'=>$newEnrollment,'fees_discount_id'=>$discount2]);
        $this->assertDatabaseCount('student_fees_deposite',1);

        // The existing Online Admission conversion also preserves the selection
        // and does not mark a failed conversion as enrolled.
        $application = DB::table('online_admissions')->insertGetId(['reference_no'=>'FA-ONLINE','firstname'=>'Online test','lastname'=>'Applicant',
            'dob'=>'2014-05-10','gender'=>'Female','class_section_id'=>1,'is_enroll'=>0,'form_status'=>1,'paid_status'=>0]);
        $onlineUrl = '/api/student-information/online-admissions/'.$application.'/enroll';
        $online = ['session_id'=>22,'admission_no'=>'FA-ON','class_section_id'=>1,'student_fee_assignment'=>'1',
            'fee_group_ids'=>[$group2Id],'fee_discount_ids'=>[$discount2]];
        $studentsBefore = DB::table('students')->count();
        $enrollmentsBefore = DB::table('student_session')->count();
        $mastersBefore = DB::table('student_fees_master')->count();
        $this->post($onlineUrl,['fee_discount_ids'=>[$expired]]+$online,['Accept'=>'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('students',$studentsBefore);
        $this->assertDatabaseCount('student_session',$enrollmentsBefore);
        $this->assertDatabaseCount('student_fees_master',$mastersBefore);
        $this->assertDatabaseHas('online_admissions',['id'=>$application,'is_enroll'=>0]);
        $enrolled = $this->post($onlineUrl,$online,['Accept'=>'application/json'])->assertCreated()->json('id');
        $onlineEnrollment = DB::table('student_session')->where('student_id',$enrolled)->value('id');
        $this->assertDatabaseHas('student_fees_master',['student_session_id'=>$onlineEnrollment,'fee_session_group_id'=>$group2Id]);
        $this->assertDatabaseHas('student_fees_discounts',['student_session_id'=>$onlineEnrollment,'fees_discount_id'=>$discount2]);
        $this->assertDatabaseHas('online_admissions',['id'=>$application,'is_enroll'=>1]);
        $this->assertDatabaseCount('student_fees_deposite',1);

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($url.'?session_id=22')->assertForbidden();
        $this->patchJson($url,$input)->assertForbidden();
    }
}
