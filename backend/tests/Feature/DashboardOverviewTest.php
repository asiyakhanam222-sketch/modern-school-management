<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;

class DashboardOverviewTest extends SchoolTestCase
{
    public function test_legacy_dashboard_aggregates_and_permission_scope(): void
    {
        $this->getJson('/api/dashboard/overview')->assertUnauthorized();
        $this->admin();$this->carry($this->login()->assertOk());
        $today=today()->toDateString();$month=substr($today,0,7);
        DB::table('sch_settings')->updateOrInsert(['id'=>1],['session_id'=>22,'start_month'=>1,'timezone'=>'UTC']);
        DB::table('academic_sessions')->where('id',22)->update(['session'=>today()->format('Y').'-'.today()->addYear()->format('y')]);
        DB::table('classes')->insert(['id'=>301,'class'=>'QA','is_active'=>'yes']);
        DB::table('sections')->insert(['id'=>301,'section'=>'A','is_active'=>'yes']);
        DB::table('class_sections')->insert(['id'=>301,'class_id'=>301,'section_id'=>301,'is_active'=>'yes']);
        DB::table('students')->insert(['id'=>301,'firstname'=>'Demo','admission_no'=>'QA301','is_active'=>'yes','admission_date'=>$today]);
        DB::table('student_session')->insert(['id'=>301,'session_id'=>22,'student_id'=>301,'class_id'=>301,'section_id'=>301,'is_leave'=>0]);
        DB::table('attendence_type')->updateOrInsert(['id'=>1],['type'=>'Present']);
        DB::table('student_attendences')->insert(['student_session_id'=>301,'date'=>$today,'attendence_type_id'=>1]);
        DB::table('fee_groups')->insert(['id'=>301,'name'=>'QA group','is_system'=>0]);
        DB::table('feetype')->insert(['id'=>301,'type'=>'QA tuition','code'=>'QA301','is_system'=>0]);
        DB::table('fee_session_groups')->insert(['id'=>301,'fee_groups_id'=>301,'session_id'=>22]);
        DB::table('fee_groups_feetype')->insert(['id'=>301,'fee_session_group_id'=>301,'fee_groups_id'=>301,'feetype_id'=>301,'session_id'=>22,'due_date'=>$today,'amount'=>'100.00']);
        DB::table('student_fees_master')->insert(['id'=>301,'student_session_id'=>301,'fee_session_group_id'=>301,'is_system'=>0]);
        DB::table('student_fees_deposite')->insert(['student_fees_master_id'=>301,'fee_groups_feetype_id'=>301,'amount_detail'=>json_encode((object)[1=>['date'=>$today,'amount'=>'30.00','amount_discount'=>'0.00','amount_fine'=>'2.00'],2=>['date'=>$today,'amount'=>'0.00','amount_discount'=>'0.00','amount_fine'=>'0.00','voided_at'=>$today]])]);
        DB::table('income_head')->insert(['id'=>301,'income_category'=>'QA donation','is_deleted'=>'no']);
        DB::table('expense_head')->insert(['id'=>301,'exp_category'=>'QA utilities','is_deleted'=>'no']);
        DB::table('income')->insert(['income_head_id'=>301,'name'=>'QA income','date'=>$today,'amount'=>'150.10','is_deleted'=>'no']);
        DB::table('income')->insert(['income_head_id'=>301,'name'=>'Archived income','date'=>$today,'amount'=>'500.00','is_deleted'=>'yes']);
        DB::table('expenses')->insert(['exp_head_id'=>301,'name'=>'QA expense','date'=>$today,'amount'=>'25.50','is_deleted'=>'no']);
        DB::table('enquiry')->insert(['name'=>'QA lead','date'=>$today,'status'=>'won','class_id'=>301]);
        DB::table('enquiry')->insert(['name'=>'QA lead 2','date'=>$today,'status'=>'active','class_id'=>301]);
        DB::table('student_applyleave')->insert(['student_session_id'=>301,'from_date'=>$today,'to_date'=>$today,'status'=>1,'approve_date'=>$today]);
        DB::table('books')->insert(['id'=>301,'book_title'=>'QA book','qty'=>5,'postdate'=>$today]);
        DB::table('book_issues')->insert(['book_id'=>301,'duereturn_date'=>$today,'is_returned'=>0]);
        $result=$this->getJson('/api/dashboard/overview?month='.$month)->assertOk()->assertJsonMissingPath('session_id')->assertJsonPath('has_session',true)->assertJsonPath('month',$month)
            ->assertJsonPath('charts.income_heads.0.amount','150.10')->assertJsonPath('charts.expense_heads.0.amount','25.50')
            ->assertJsonPath('library.total',5)->assertJsonPath('library.issued',1)->assertJsonPath('library.available',4)
            ->assertJsonPath('attendance.0.total',1)->json();
        $metrics=collect($result['metrics'])->keyBy('key');
        $this->assertSame('32.00',$metrics['monthly_fees']['value']);
        $this->assertSame('25.50',$metrics['monthly_expenses']['value']);
        $this->assertSame(1,$metrics['students']['value']);
        $this->assertSame(1,$metrics['head_count']['value']);
        $this->assertSame('32.00',collect($result['charts']['daily'])->firstWhere('date',$today)['fees']);
        $this->assertCount(12,$result['charts']['session']);
        $this->assertSame('32.00',collect($result['charts']['session'])->firstWhere('date',$month)['fees']);
        $progress=collect($result['progress'])->keyBy('key');
        $this->assertSame(1,$progress['converted']['value']);
        $this->assertSame(2,$progress['converted']['total']);
        $this->assertSame(1,$progress['student_leave']['value']);
        $this->assertSame(1,collect($result['breakdowns']['fees']['rows'])->firstWhere('label','Partial')['value']);
        $this->getJson('/api/dashboard/overview?month=2026-13')->assertUnprocessable();
        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $grant=DB::table('permission_category')->where('short_code','income_donut_graph')->value('id');
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$grant],['can_view'=>1,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson('/api/dashboard/overview?month='.$month)->assertOk()->assertJsonPath('charts.income_heads.0.amount','150.10')
            ->assertJsonCount(0,'metrics')->assertJsonCount(0,'progress')->assertJsonMissingPath('charts.daily')->assertJsonMissingPath('library')->assertJsonMissingPath('attendance');
    }

    public function test_calendar_opaque_query_references_and_visibility(): void
    {
        $this->admin();$this->carry($this->login()->assertOk());
        $today=today()->toDateString();$month=substr($today,0,7);$base='/api/dashboard/events';
        DB::table('events')->insert(['id'=>999,'event_title'=>'Other staff private event','event_type'=>'private','event_for'=>999,'role_id'=>7,'start_date'=>$today.' 09:00:00','end_date'=>$today.' 10:00:00','event_color'=>'#486C8B']);
        $payload=['title'=>'QA meeting','description'=>'QA','start'=>$today.'T09:00','end'=>$today.'T10:00','type'=>'private','color'=>'#486C8B'];
        $this->postJson($base,$payload)->assertCreated()->assertJsonMissingPath('id');
        $rows=$this->getJson($base.'?month='.$month)->assertOk()->assertJsonCount(1,'events')->assertJsonMissingPath('events.0.id')->assertJsonPath('events.0.title','QA meeting')->json('events');
        $ref=$rows[0]['ref'];$query='?'.http_build_query(['ref'=>$ref]);
        $this->patchJson($base.$query,['title'=>'QA meeting updated']+$payload)->assertOk();
        $this->patchJson($base.'?ref=999',$payload)->assertNotFound();
        $this->patchJson($base.'?'.http_build_query(['ref'=>Crypt::encryptString('dashboard-event:999')]),$payload)->assertNotFound();
        $this->deleteJson($base.$query,['confirmed'=>false])->assertUnprocessable();
        $this->deleteJson($base.$query,['confirmed'=>true])->assertOk();
        $this->getJson($base.'?month='.$month)->assertOk()->assertJsonCount(0,'events');
        $this->assertDatabaseHas('events',['id'=>999]);
    }

    public function test_unread_notices_scoped_and_dismissed_by_query_reference(): void
    {
        $this->admin();$this->carry($this->login()->assertOk());
        $date=today()->toDateString();
        DB::table('send_notification')->insert(['id'=>810,'title'=>'Visible note','publish_date'=>$date,'visible_staff'=>'yes','created_id'=>999]);
        DB::table('notification_roles')->insert(['send_notification_id'=>810,'role_id'=>7]);
        DB::table('send_notification')->insert(['id'=>811,'title'=>'Other role note','publish_date'=>$date,'visible_staff'=>'yes','created_id'=>999]);
        DB::table('notification_roles')->insert(['send_notification_id'=>811,'role_id'=>2]);
        $ref=$this->getJson('/api/dashboard/unread-notices')->assertOk()->assertJsonCount(1,'notices')->assertJsonMissingPath('notices.0.id')->json('notices.0.ref');
        $this->postJson('/api/dashboard/unread-notices/read?ref=810')->assertNotFound();
        $this->postJson('/api/dashboard/unread-notices/read?'.http_build_query(['ref'=>Crypt::encryptString('dashboard-notice:811')]))->assertNotFound();
        $this->postJson('/api/dashboard/unread-notices/read?'.http_build_query(['ref'=>$ref]))->assertOk();
        $this->getJson('/api/dashboard/unread-notices')->assertOk()->assertJsonCount(0,'notices');
        $this->assertDatabaseHas('read_notification',['notification_id'=>810]);
        $this->assertDatabaseMissing('read_notification',['notification_id'=>811]);
    }
}
