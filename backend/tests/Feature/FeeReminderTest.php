<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class FeeReminderTest extends SchoolTestCase
{
    public function test_settings_edit_and_preview_actual_fee_and_transport_balances(): void
    {
        $url = '/api/finance/reminders';
        $this->getJson($url)->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        Mail::fake();
        Http::fake();

        $this->getJson($url)->assertOk()->assertJsonCount(0,'rules');
        $this->postJson($url.'/initialize')->assertOk()->assertJsonCount(4,'rules')
            ->assertJsonPath('rules.0.day',2)->assertJsonPath('rules.1.day',5)->assertJsonPath('rules.2.reminder_type','after')->assertJsonPath('rules.3.is_active',false);
        $this->postJson($url.'/initialize')->assertConflict();
        $this->assertDatabaseCount('fees_reminder',4);
        DB::table('notification_setting')->insert(['type'=>'fees_reminder','subject'=>'Fees reminder',
            'template'=>'Hello {{student_name}}, balance {{due_amount}} for {{fee_type}} due {{due_date}}.',
            'is_mail'=>1,'is_sms'=>1,'is_whatsapp'=>1,'is_guardian_recipient'=>1,'template_id'=>'PRIVATE-SHOULD-NOT-SHOW']);
        $settings = $this->getJson($url)->assertOk()->assertJsonCount(4,'rules')->assertJsonPath('can_edit', true)
            ->assertJsonPath('template.channels.email', true)->assertJsonPath('delivery_available', false)
            ->assertJsonMissingPath('template.template_id');
        $revision = $settings->json('revision');
        $rules = [
            ['id'=>1,'day'=>2,'is_active'=>true],['id'=>2,'day'=>2,'is_active'=>true],
            ['id'=>3,'day'=>3,'is_active'=>true],['id'=>4,'day'=>5,'is_active'=>false],
        ];
        $this->patchJson($url,['revision'=>$revision,'rules'=>array_slice($rules,0,3)])->assertUnprocessable();
        $bad = $rules; $bad[0]['day']=-1;
        $this->patchJson($url,['revision'=>$revision,'rules'=>$bad])->assertUnprocessable();
        $bad = $rules; $bad[0]['id']=999;
        $this->patchJson($url,['revision'=>$revision,'rules'=>$bad])->assertUnprocessable();
        $this->patchJson($url,['revision'=>$revision,'rules'=>$rules])->assertOk()->assertJsonPath('rules.2.day',3)
            ->assertJsonPath('rules.0.is_active',true);
        $this->assertDatabaseHas('fees_reminder',['id'=>3,'day'=>3,'is_active'=>1]);
        $this->patchJson($url,['revision'=>$revision,'rules'=>$rules])->assertConflict();
        // Preview is read-only, not a scheduled send.
        $this->getJson($url.'/preview?as_of=2026-12-20')->assertOk()->assertJsonPath('total',0);
        $this->getJson($url.'/preview?as_of=2026-13-01')->assertUnprocessable();

        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert([
            ['id'=>1,'firstname'=>'Alex','middlename'=>'Test','lastname'=>'One','admission_no'=>'S-1','is_active'=>'yes'],
            ['id'=>2,'firstname'=>'Disabled','middlename'=>null,'lastname'=>null,'admission_no'=>'S-2','is_active'=>'no'],
            ['id'=>3,'firstname'=>'Withdrawn','middlename'=>null,'lastname'=>null,'admission_no'=>'S-3','is_active'=>'yes'],
        ]);
        DB::table('student_session')->insert([
            ['id'=>1,'session_id'=>22,'student_id'=>1,'class_id'=>1,'section_id'=>1,'is_leave'=>0],
            ['id'=>2,'session_id'=>22,'student_id'=>2,'class_id'=>1,'section_id'=>1,'is_leave'=>0],
            ['id'=>3,'session_id'=>22,'student_id'=>3,'class_id'=>1,'section_id'=>1,'is_leave'=>1],
        ]);
        DB::table('fee_groups')->insert(['id'=>1,'name'=>'Year','is_system'=>0]);
        DB::table('feetype')->insert(['id'=>1,'type'=>'Tuition','code'=>'T','is_system'=>0]);
        DB::table('fee_session_groups')->insert(['id'=>1,'fee_groups_id'=>1,'session_id'=>22]);
        DB::table('fee_groups_feetype')->insert([
            ['id'=>1,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'100.55','due_date'=>'2026-12-22'],
            ['id'=>2,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'80.00','due_date'=>'2026-12-17'],
            ['id'=>3,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'99.00','due_date'=>'2026-12-21'],
            ['id'=>4,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'10.00','due_date'=>'2026-12-22'],
            ['id'=>5,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,'amount'=>'30.00','due_date'=>'2026-12-22'],
        ]);
        DB::table('student_fees_master')->insert([
            ['id'=>1,'student_session_id'=>1,'fee_session_group_id'=>1,'is_system'=>0],
            ['id'=>2,'student_session_id'=>2,'fee_session_group_id'=>1,'is_system'=>0],
            ['id'=>3,'student_session_id'=>3,'fee_session_group_id'=>1,'is_system'=>0],
        ]);
        $entry=fn($amount,$discount='0.00') => json_encode((object)[1=>['date'=>'2026-12-19','amount'=>$amount,'amount_discount'=>$discount,'amount_fine'=>'99.00']]);
        DB::table('student_fees_deposite')->insert([
            ['id'=>1,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>1,'student_transport_fee_id'=>null,'amount_detail'=>$entry('30.00','10.00')],
            ['id'=>2,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>4,'student_transport_fee_id'=>null,'amount_detail'=>$entry('10.00')],
            ['id'=>3,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>5,'student_transport_fee_id'=>null,'amount_detail'=>'unreadable'],
            ['id'=>4,'student_fees_master_id'=>null,'fee_groups_feetype_id'=>null,'student_transport_fee_id'=>1,'amount_detail'=>$entry('5.00')],
        ]);
        DB::table('route_pickup_point')->insert(['id'=>1,'session_id'=>22,'fees'=>'20.00']);
        DB::table('transport_feemaster')->insert(['id'=>1,'session_id'=>22,'month'=>'December','due_date'=>'2026-12-22']);
        DB::table('student_transport_fees')->insert(['id'=>1,'student_session_id'=>1,'transport_feemaster_id'=>1,'route_pickup_point_id'=>1]);

        $result = $this->getJson($url.'/preview?as_of=2026-12-20')->assertOk()->assertJsonPath('total',3)
            ->assertJsonPath('total_due','155.55')->assertJsonPath('skipped_charges',1)
            ->assertJsonPath('rows.0.balance','80.00')->assertJsonPath('rows.1.balance','60.55')
            ->assertJsonPath('rows.1.message','Hello Alex Test One, balance 60.55 for Tuition due 2026-12-22.')
            ->assertJsonPath('rows.1.discount','10.00')->assertJsonCount(2,'rows.1.matched_rules')->assertJsonPath('rows.2.category','transport')
            ->assertJsonPath('rows.2.balance','15.00')->assertJsonMissingPath('rows.0.guardian_email')->assertJsonPath('delivery_available',false);
        $this->getJson($url.'/preview?as_of=2026-12-25')->assertOk()->assertJsonPath('total',2);
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertDatabaseCount('messages',0);
        $this->assertDatabaseCount('student_fees_deposite',4);

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($url)->assertForbidden();
        $this->patchJson($url,['revision'=>$revision,'rules'=>$rules])->assertForbidden();
        $this->getJson($url.'/preview?as_of=2026-12-20')->assertForbidden();
        $grant=DB::table('permission_category')->where('short_code','fees_reminder')->value('id');
        $this->assertNotNull($grant);
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$grant],['can_view'=>1,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $this->getJson($url)->assertOk()->assertJsonPath('can_edit',false)->assertJsonPath('can_preview',false);
        $this->postJson($url.'/initialize')->assertForbidden();
        $this->patchJson($url,['revision'=>$revision,'rules'=>$rules])->assertForbidden();
        $this->getJson($url.'/preview?as_of=2026-12-20')->assertForbidden();
    }
}
