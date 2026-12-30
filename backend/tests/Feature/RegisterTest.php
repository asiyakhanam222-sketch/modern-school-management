<?php

namespace Tests\Feature;

use Database\Seeders\AttendanceTypeSeeder;
use Illuminate\Support\Facades\DB;

class RegisterTest extends SchoolTestCase
{
    public function test_register_and_dashboard(): void
    {
        $this->getJson('/api/dashboard')->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $section = $this->postJson('/api/academics/sections', ['section' => 'A'])->assertCreated()->json('id');
        $this->postJson('/api/academics/classes', ['class' => 'Five', 'section_ids' => [$section]])->assertCreated();
        $pair = $this->getJson('/api/students/options')->assertOk()->json('pairs.0.id');
        $fields = ['admission_no' => 'A01', 'firstname' => 'Jo', 'session_id' => 22];
        $this->postJson('/api/students', $fields + ['class_section_id' => 999])->assertUnprocessable();
        $id = $this->postJson('/api/students', $fields + ['class_section_id' => $pair])->assertCreated()->json('id');
        $this->postJson('/api/students', $fields + ['class_section_id' => $pair])->assertUnprocessable();
        $this->assertDatabaseCount('student_session', 1);
        $this->patchJson('/api/students/'.$id, ['session_id' => 23] + $fields)->assertUnprocessable();
        $this->patchJson('/api/students/'.$id, ['firstname' => 'Jane'] + $fields)->assertOk();
        $this->getJson('/api/students?search=Jane')->assertOk()->assertJsonPath('records.data.0.class', 'Five');
        $enrollment = DB::table('student_session')->value('id');
        $this->seed(AttendanceTypeSeeder::class);
        $this->seed(AttendanceTypeSeeder::class);
        $this->assertDatabaseCount('attendence_type', 6);
        $url='/api/students/attendance';
        $options=$this->getJson($url)->assertOk()->assertJsonCount(5,'types')->json();
        $pairRef=$options['pairs'][0]['ref'];
        $date=$options['today'];
        $query='?pair='.rawurlencode($pairRef).'&date='.$date;
        $roster=$this->getJson($url.$query)->assertOk()->assertJsonCount(1,'rows')->assertJsonMissingPath('rows.0.id')->json();
        $ref=$roster['rows'][0]['ref'];$status=$roster['types'][0]['ref'];
        $fields=['session_ref'=>$roster['session_ref'],'status_ref'=>$status,'revision'=>null,'confirmed'=>true];
        $path=$url.$query.'&ref='.rawurlencode($ref);
        $this->postJson($path,['status_ref'=>\Illuminate\Support\Facades\Crypt::encryptString('attendance:type:2')]+$fields)->assertUnprocessable();
        $this->postJson($url.'?pair='.rawurlencode($pairRef).'&date='.today()->addDays(2)->toDateString().'&ref='.rawurlencode($ref),$fields)->assertUnprocessable();
        $this->postJson($path,$fields)->assertOk();
        $this->postJson($path,$fields)->assertConflict();
        $revision=$this->getJson($url.$query)->assertOk()->json('rows.0.revision');
        $this->postJson($path,['revision'=>$revision,'remark'=>'On time']+$fields)->assertOk();
        $this->postJson($url.'/'.$enrollment,$fields)->assertNotFound();
        $this->assertDatabaseCount('student_attendences', 1);
        DB::table('student_fees_master')->insert(['id' => 1, 'student_session_id' => $enrollment]);
        DB::table('student_fees_deposite')->insert(['student_fees_master_id' => 1, 'amount_detail' => '{"1":{"amount":10}}']);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('enrollment', 1)->assertJsonPath('attendance.0.total', 1)->assertJsonPath('deposits', 1);
        $this->deleteJson('/api/students/'.$id, ['session_id' => 23])->assertConflict();
        $this->deleteJson('/api/students/'.$id, ['session_id' => 22])->assertOk();
        $this->getJson('/api/dashboard')->assertJsonPath('enrollment', 0);
        $this->assertDatabaseHas('student_session', ['is_leave' => 1]);
        $this->assertDatabaseCount('students', 1);
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->getJson('/api/dashboard')->assertUnauthorized();
    }

    public function test_notices_and_permissions(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        foreach ([1, 2, 3] as $id) {
            DB::table('send_notification')->insert(['id' => $id, 'visible_staff' => 'yes', 'publish_date' => $id === 2 ? today()->addDay() : today(), 'message' => '<p>News</p>']);
            DB::table('notification_roles')->insert(['send_notification_id' => $id, 'role_id' => $id === 3 ? 2 : 7]);
        }
        $this->getJson('/api/notices')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.message', 'News');
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson('/api/students')->assertForbidden();
        $this->postJson('/api/students', [])->assertForbidden();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonMissingPath('enrollment');
    }
}
