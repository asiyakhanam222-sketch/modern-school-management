<?php

namespace Tests\Feature;

use App\Services\FeeReminderDispatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class FeeReminderDispatchTest extends SchoolTestCase
{
    private const URL='/api/finance/reminders/automation';

    public function test_automation_requires_both_approvals_rechecks_balances_and_never_repeats_claims(): void
    {
        // Real recipients/providers are never used. All DB state is in memory.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 19:00:00','UTC'));
        try {
            $this->runSyntheticSchool();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_transport_dispatch_uses_due_month_and_skips_unresolved_and_invalid_contacts(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        DB::table('sch_settings')->insert(['id'=>1,'name'=>'Synthetic school','timezone'=>'Asia/Kolkata']);
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        (require database_path('migrations/2026_12_28_000004_create_fee_reminder_dispatch_tables.php'))->up();
        config(['fee-reminders.enabled'=>true,'mail.default'=>'array','services.school_sms'=>['endpoint'=>'https://sms.example.test/send','token'=>'fake']]);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['https://sms.example.test/send'=>Http::response(['accepted'=>true],200)]);
        $date=app(\App\Services\FeeReminderService::class)->today();
        DB::table('fees_reminder')->insert(['id'=>1,'day'=>0,'reminder_type'=>'before','is_active'=>1]);
        DB::table('notification_setting')->insert([
            'type'=>'fees_reminder','subject'=>'Transport reminder','template'=>'{{fee_type}} balance {{due_amount}}.',
            'is_sms'=>1,'is_guardian_recipient'=>1,'is_mail'=>'no'
        ]);
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        for($i=1;$i<=5;$i++){
            DB::table('students')->insert(['id'=>$i,'firstname'=>'Synthetic '.$i,'admission_no'=>'TR-'.$i,'is_active'=>'yes',
                'guardian_phone'=>$i===4?'invalid':'+91999999999'.$i]);
            DB::table('student_session')->insert(['id'=>$i,'session_id'=>22,'student_id'=>$i,'class_id'=>1,'section_id'=>1,'is_leave'=>0]);
        }
        DB::table('route_pickup_point')->insert(['id'=>1,'session_id'=>22,'fees'=>'120.00']);
        DB::table('transport_feemaster')->insert(['id'=>1,'session_id'=>22,'month'=>'Synthetic month','due_date'=>$date]);
        for($i=1;$i<=5;$i++)DB::table('student_transport_fees')->insert(['id'=>$i,'student_session_id'=>$i,'transport_feemaster_id'=>1,'route_pickup_point_id'=>1]);
        DB::table('student_fees_processing')->insert(['id'=>1,'student_transport_fee_id'=>2,'is_active'=>'1']);
        DB::table('offline_fees_payments')->insert(['id'=>1,'student_session_id'=>3,'student_transport_fee_id'=>3,'is_active'=>'0']);
        DB::table('student_fees_deposite')->insert(['id'=>1,'student_transport_fee_id'=>5,'amount_detail'=>json_encode((object)[1=>['date'=>$date,'amount'=>'120.00','amount_fine'=>'0.00','amount_discount'=>'0.00']])]);
        $state=$this->getJson(self::URL)->assertOk()->assertJsonPath('channels.email.selected',false)->assertJsonPath('channels.sms.ready',true)->json();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>$state['revision']])->assertOk()->assertJsonPath('effective',true);
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('1 accepted, 0 unconfirmed, 3 skipped')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn($request)=>$request['to']==='+919999999991'&&$request['message']==="Transport reminder\nSynthetic month balance 120.00.");
        Mail::assertNothingSent();
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'transport:1','status'=>'accepted','channel'=>'sms']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'transport:2','status'=>'skipped','result_code'=>'online_payment_pending']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'transport:3','status'=>'skipped','result_code'=>'offline_payment_pending']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'transport:4','status'=>'skipped','result_code'=>'invalid_recipient']);
        $this->assertDatabaseMissing('fee_reminder_deliveries',['charge_key'=>'transport:5']);
        $this->assertDatabaseCount('fee_reminder_deliveries',4);
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('0 accepted, 0 unconfirmed, 0 skipped, 4 prior claims')->assertSuccessful();
        Http::assertSentCount(1);
    }

    private function runSyntheticSchool(): void
    {
        config(['fee-reminders.enabled'=>false,'mail.default'=>'array']);
        Http::preventStrayRequests();
        Http::fake(['https://sms.example.test/send'=>Http::response(['accepted'=>false],502)]);
        $this->getJson(self::URL)->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        DB::table('sch_settings')->insert(['id'=>1,'name'=>'Synthetic school','timezone'=>'Asia/Kolkata','currency'=>'INR','currency_symbol'=>'Rs']);
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $setup=$this->getJson(self::URL)->assertOk()->assertJsonPath('schema_ready',false)->assertJsonPath('effective',false)->json();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>$setup['revision']])->assertStatus(503);
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('no messages sent')->assertSuccessful();
        Http::assertNothingSent();

        (require database_path('migrations/2026_12_28_000004_create_fee_reminder_dispatch_tables.php'))->up();
        DB::table('fees_reminder')->insert([
            ['id'=>1,'reminder_type'=>'before','day'=>0,'is_active'=>1],
            ['id'=>2,'reminder_type'=>'after','day'=>0,'is_active'=>1],
        ]);
        DB::table('notification_setting')->insert([
            'type'=>'fees_reminder','subject'=>'Fees reminder for {{student_name}}','template'=>'Balance {{due_amount}} due {{due_date}}.',
            'is_mail'=>1,'is_sms'=>1,'is_whatsapp'=>1,'is_notification'=>1,'is_student_recipient'=>1,'is_guardian_recipient'=>1
        ]);
        DB::table('classes')->insert(['id'=>1,'class'=>'Five']);
        DB::table('sections')->insert(['id'=>1,'section'=>'A']);
        DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
        DB::table('students')->insert([
            ['id'=>1,'firstname'=>'Synthetic student','admission_no'=>'R-1','is_active'=>'yes','email'=>'student@example.test','guardian_email'=>'student@example.test','mobileno'=>'+919999999999','guardian_phone'=>'+919999999999'],
            ['id'=>2,'firstname'=>'Inactive student','admission_no'=>'R-2','is_active'=>'no','email'=>'inactive@example.test','guardian_email'=>'inactive@example.test','mobileno'=>'+919999999998','guardian_phone'=>'+919999999998'],
        ]);
        DB::table('student_session')->insert([
            ['id'=>1,'session_id'=>22,'student_id'=>1,'class_id'=>1,'section_id'=>1,'is_leave'=>0],
            ['id'=>2,'session_id'=>22,'student_id'=>2,'class_id'=>1,'section_id'=>1,'is_leave'=>0],
            ['id'=>3,'session_id'=>21,'student_id'=>1,'class_id'=>1,'section_id'=>1,'is_leave'=>0],
        ]);
        DB::table('fee_groups')->insert(['id'=>1,'name'=>'Annual','is_system'=>0]);
        DB::table('feetype')->insert(['id'=>1,'type'=>'Tuition','code'=>'T','is_system'=>0]);
        DB::table('fee_session_groups')->insert(['id'=>1,'fee_groups_id'=>1,'session_id'=>22]);
        foreach([1,2,3,4,5,6] as $line) DB::table('fee_groups_feetype')->insert([
            'id'=>$line,'fee_session_group_id'=>1,'fee_groups_id'=>1,'feetype_id'=>1,'session_id'=>22,
            'amount'=>'100.00','due_date'=>$line===6?'2026-12-25':'2026-12-24'
        ]);
        DB::table('student_fees_master')->insert([
            ['id'=>1,'student_session_id'=>1,'fee_session_group_id'=>1,'is_system'=>0],
            ['id'=>2,'student_session_id'=>2,'fee_session_group_id'=>1,'is_system'=>0],
            ['id'=>3,'student_session_id'=>3,'fee_session_group_id'=>1,'is_system'=>0],
        ]);
        $payment=fn(string $amount,string $discount='0.00')=>json_encode((object)[1=>['date'=>'2026-12-23','amount'=>$amount,'amount_discount'=>$discount,'amount_fine'=>'0.00']]);
        DB::table('student_fees_deposite')->insert([
            ['id'=>1,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>1,'student_transport_fee_id'=>null,'amount_detail'=>$payment('40.00','10.00')],
            ['id'=>2,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>2,'student_transport_fee_id'=>null,'amount_detail'=>$payment('100.00')],
        ]);
        DB::table('student_fees_processing')->insert(['id'=>1,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>3,'is_active'=>'1']);
        DB::table('offline_fees_payments')->insert(['id'=>1,'student_session_id'=>1,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>4,'is_active'=>'0']);
        // A second eligible line is paid while the first recipient's provider is
        // mocked below, proving the dispatch rechecks each actual balance.
        DB::table('student_fees_deposite')->insert(['id'=>3,'student_fees_master_id'=>1,'fee_groups_feetype_id'=>5,'amount_detail'=>$payment('0.00')]);

        $state=$this->getJson(self::URL)->assertOk()->assertJsonPath('as_of','2026-12-24')->assertJsonPath('session',22)
            ->assertJsonPath('schema_ready',true)->assertJsonPath('enabled',false)->assertJsonPath('operational',false)->json();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>$state['revision']])->assertUnprocessable();
        config([
            'fee-reminders.enabled'=>true,'mail.default'=>'smtp',
            'mail.mailers.smtp.host'=>'mail.example.test','mail.mailers.smtp.port'=>587,
            'mail.from.address'=>'school@example.test',
            'services.school_sms'=>['endpoint'=>'https://sms.example.test/send','token'=>'test-never-send-live'],
        ]);
        $state=$this->getJson(self::URL)->assertOk()->assertJsonPath('channels.email.ready',true)->assertJsonPath('channels.sms.ready',true)
            ->assertJsonPath('channels.whatsapp.ready',false)->assertJsonPath('channels.portal.ready',false)->assertJsonPath('effective',false)->json();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>false,'revision'=>$state['revision']])->assertUnprocessable();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>str_repeat('x',64)])->assertConflict();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>$state['revision']])->assertOk()
            ->assertJsonPath('enabled',true)->assertJsonPath('effective',true);

        // CLI dry run and HTTP previews cannot create claims or send messages.
        $this->postJson('/api/academics/context',['session_id'=>21])->assertOk();
        $this->getJson('/api/finance/reminders/preview?as_of=2026-12-24')->assertOk()->assertJsonPath('total',0);
        $this->artisan('school:fee-reminders')->expectsOutputToContain('preview: 4 matched charges')->assertSuccessful();
        $this->assertDatabaseCount('fee_reminder_deliveries',0);
        Http::assertNothingSent();

        Mail::shouldReceive('raw')->once()->withArgs(fn($body,$callback)=>$body==='Balance 50.00 due 2026-12-24.')
            ->andReturnUsing(function()use($payment){
                DB::table('student_fees_deposite')->where('id',3)->update(['amount_detail'=>$payment('100.00')]);
                return true;
            });
        // Email accepted; SMS provider failure is deliberately unconfirmed.
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('1 accepted, 1 unconfirmed')->assertFailed();
        Http::assertSentCount(1);
        Http::assertSent(fn($request)=>$request['to']==='+919999999999'&&$request['message']==="Fees reminder for Synthetic student\nBalance 50.00 due 2026-12-24.");
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'fee:1:1','channel'=>'email','status'=>'accepted']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'fee:1:1','channel'=>'sms','status'=>'unconfirmed']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'fee:1:3','status'=>'skipped','result_code'=>'online_payment_pending']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'fee:1:4','status'=>'skipped','result_code'=>'offline_payment_pending']);
        $this->assertDatabaseHas('fee_reminder_deliveries',['charge_key'=>'fee:1:5','status'=>'skipped','result_code'=>'charge_changed_or_paid']);
        $this->assertDatabaseMissing('fee_reminder_deliveries',['charge_key'=>'fee:1:2']);
        $this->assertDatabaseMissing('fee_reminder_deliveries',['charge_key'=>'fee:1:6']);
        $this->assertDatabaseMissing('fee_reminder_deliveries',['session_id'=>21]);
        $this->assertDatabaseMissing('fee_reminder_deliveries',['enrollment_id'=>2]);
        $saved=DB::table('fee_reminder_deliveries')->count();
        $this->assertGreaterThan(2,$saved);
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('0 accepted, 0 unconfirmed')->assertSuccessful();
        $this->assertDatabaseCount('fee_reminder_deliveries',$saved);
        Http::assertSentCount(1);
        $status=$this->getJson(self::URL)->assertOk()->assertJsonPath('effective',true)->assertJsonMissingPath('history.0.recipient_hash');
        $this->assertStringNotContainsString('student@example.test',$status->getContent());
        $this->assertStringNotContainsString('test-never-send-live',$status->getContent());
        $this->assertDatabaseCount('messages',0);

        DB::table('staff')->update(['is_active'=>0]);
        $this->assertFalse(app(FeeReminderDispatch::class)->state()['effective']);
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('no messages sent')->assertSuccessful();
        DB::table('staff')->update(['is_active'=>1]);
        DB::table('notification_setting')->where('type','fees_reminder')->update(['template'=>'New message {{due_amount}}.','is_sms'=>'no']);
        $status=$this->getJson(self::URL)->assertOk()->assertJsonPath('enabled',true)->assertJsonPath('approval_current',false)->assertJsonPath('effective',false)->assertJsonPath('channels.sms.selected',false)->json();
        $this->artisan('school:fee-reminders',['--dispatch'=>true])->expectsOutputToContain('no messages sent')->assertSuccessful();
        $this->patchJson(self::URL,['enabled'=>false,'confirmed'=>true,'revision'=>$status['revision']])->assertOk()->assertJsonPath('enabled',false);
        $this->assertDatabaseCount('fee_reminder_deliveries',$saved);

        DB::table('staff_roles')->update(['role_id'=>2]);
        DB::table('roles_permissions')->where('role_id',2)->update(['can_view'=>0,'can_add'=>0,'can_edit'=>0,'can_delete'=>0]);
        $grant=DB::table('permission_category')->where('short_code','fees_reminder')->value('id');
        DB::table('roles_permissions')->updateOrInsert(['role_id'=>2,'perm_cat_id'=>$grant],['can_view'=>1,'can_add'=>0,'can_edit'=>1,'can_delete'=>0]);
        $limited=$this->getJson(self::URL)->assertOk()->assertJsonPath('can_manage',false)->assertJsonCount(0,'history')->json();
        $this->patchJson(self::URL,['enabled'=>true,'confirmed'=>true,'revision'=>$limited['revision']])->assertForbidden();
        Http::assertSentCount(1);
    }
}
