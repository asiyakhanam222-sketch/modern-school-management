<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\{DB,Mail,Http,Notification,Storage};
class CommunicateWorkspaceTest extends SchoolTestCase{
 public function test_communication_workspaces_are_scoped_and_safe():void{
  config(['communicate.enabled'=>false,'communicate.simulation'=>false]);Mail::fake();Http::preventStrayRequests();Http::fake(['sms.example.test/*'=>Http::response(['accepted'=>true],200)]);Notification::fake();
  $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();$p='/api/communicate/workspace/';
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
  $this->postJson('/api/students',['session_id'=>22,'firstname'=>'Student','admission_no'=>'COMM-01','class_section_id'=>1,'guardian_name'=>'Parent','guardian_email'=>'parent@example.test','guardian_phone'=>'9999999999'])->assertCreated();
  foreach(['announcements','email','sms','history','schedule','credentials','email-template','sms-template'] as $mode)$this->getJson($p.$mode)->assertOk()->assertJsonMissingPath('rows.0.id');
  $body=['confirmed'=>true,'title'=>'Test email','message'=>'Test message'];
  $template=$this->postJson($p.'email-template',$body)->assertOk()->json('ref');
  $this->patchJson($p.'email-template?ref='.$template,['title'=>'Updated template']+$body)->assertOk();
  $this->postJson($p.'sms-template',$body)->assertOk();
  $this->patchJson($p.'email-template?ref=1',$body)->assertNotFound();
  $roles=$this->getJson($p.'announcements')->assertOk()->json('roles');
  $notice=$this->postJson($p.'announcements',$body+['date'=>today()->toDateString(),'publish_date'=>today()->toDateString(),'student'=>true,'parent'=>false,'roles'=>[$roles[0]['ref']]])->assertOk()->json('ref');
  $this->getJson($p.'announcements')->assertOk()->assertJsonPath('rows.0.ref',$notice)->assertJsonPath('rows.0.student',true)->assertJsonCount(1,'rows.0.roles');
  $data=$this->getJson($p.'email?audience=parent')->assertOk()->json();
  $recipient=collect($data['recipients'])->firstWhere('eligible',true)['ref'];
  $compose=$body+['session_ref'=>$data['session_ref'],'audience'=>'parent','selection'=>[$recipient],'template_ref'=>$template];
  $this->postJson($p.'email',$compose)->assertStatus(503);
  $ref=$this->postJson($p.'email',$compose+['schedule_at'=>now()->addDay()->format('Y-m-d H:i:s')])->assertOk()->json('ref');
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.ref',$ref)->assertJsonPath('rows.0.status','queued')->assertJsonPath('rows.0.count',1);
  $this->patchJson($p.'schedule?ref='.$ref,['confirmed'=>true,'dispatch'=>true])->assertStatus(503);
  $this->patchJson($p.'schedule?ref='.$ref,$body+['schedule_at'=>now()->addDays(2)->format('Y-m-d H:i:s')])->assertOk();
  $this->deleteJson($p.'schedule?ref='.$ref,['confirmed'=>true])->assertOk();
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.status','cancelled');
  $this->deleteJson($p.'email-template?ref='.$template,['confirmed'=>true])->assertUnprocessable();
  $this->postJson($p.'credentials',$compose)->assertStatus(503);
  $this->get($p.'schedule/export/pdf')->assertOk()->assertHeader('Content-Type','application/pdf');
  Mail::assertNothingSent();Http::assertNothingSent();Notification::assertNothingSent();
  config(['communicate.enabled'=>true,'communicate.schedule_enabled'=>true,'services.school_sms.endpoint'=>'https://sms.example.test/send','services.school_sms.token'=>'fake']);
  Http::preventStrayRequests();Http::fake(['sms.example.test/*'=>Http::response(['accepted'=>true],200)]);
  $sms=$this->getJson($p.'sms?audience=parent')->assertOk()->json();$target=collect($sms['recipients'])->firstWhere('eligible',true)['ref'];
  $queued=$this->postJson($p.'sms',$body+['session_ref'=>$sms['session_ref'],'audience'=>'parent','selection'=>[$target],'schedule_at'=>now()->addDay()->format('Y-m-d H:i:s')])->assertOk()->json('ref');
  DB::table('messages')->where('send_through','sms')->update(['schedule_date_time'=>now()->subMinute()]);
  $this->artisan('school:communicate-dispatch')->expectsOutput('1 due batches processed.')->assertSuccessful();
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.ref',$queued)->assertJsonPath('rows.0.status','accepted');
  $this->artisan('school:communicate-dispatch')->expectsOutput('0 due batches processed.')->assertSuccessful();
  Http::assertSentCount(1);Mail::assertNothingSent();Notification::assertNothingSent();
 }

 public function test_local_simulation_never_dispatches_or_creates_recovery_tokens():void{
  config(['communicate.simulation'=>true,'communicate.enabled'=>true,'communicate.schedule_enabled'=>true,'mail.default'=>'smtp','services.school_sms.endpoint'=>'https://sms.example.test/send','services.school_sms.token'=>'fake']);
  Mail::fake();Http::preventStrayRequests();Http::fake(['sms.example.test/*'=>Http::response(['accepted'=>true],200)]);Notification::fake();
  $this->admin();$this->carry($this->login()->assertOk());$this->postJson('/api/academics/sessions/22/activate')->assertOk();$p='/api/communicate/workspace/';
  DB::table('sch_settings')->update(['student_panel_login'=>1,'parent_panel_login'=>1]);
  DB::table('classes')->insert(['id'=>1,'class'=>'Five']);DB::table('sections')->insert(['id'=>1,'section'=>'A']);DB::table('class_sections')->insert(['id'=>1,'class_id'=>1,'section_id'=>1]);
  $student=$this->postJson('/api/students',['session_id'=>22,'firstname'=>'Student','admission_no'=>'COMM-SIM','class_section_id'=>1,'email'=>'student@example.test','guardian_name'=>'Parent','guardian_email'=>'parent@example.test','guardian_phone'=>'9999999999'])->assertCreated()->json('id');
  $password='Synthetic-QA-password-123';
  $this->postJson('/api/students/'.$student.'/family/portal/parent',['session_id'=>22,'email'=>'parent@example.test','password'=>$password,'password_confirmation'=>$password,'verified'=>true])->assertOk();
  $account=\App\Models\User::where('email','parent@example.test')->firstOrFail();$hash=$account->password;
  $body=['confirmed'=>true,'title'=>'Simulation','message'=>'Test only','audience'=>'parent'];
  $email=$this->getJson($p.'email?audience=parent')->assertOk()->assertJsonPath('simulation_enabled',true)->assertJsonPath('delivery_enabled',false)->json();
  $target=collect($email['recipients'])->firstWhere('eligible',true)['ref'];
  $compose=$body+['session_ref'=>$email['session_ref'],'selection'=>[$target]];
  $ref=$this->postJson($p.'email',$compose)->assertOk()->json('ref');
  $this->getJson($p.'history')->assertOk()->assertJsonPath('rows.0.ref',$ref)->assertJsonPath('rows.0.status','simulated')->assertJsonPath('rows.0.simulation',true);
  $this->assertDatabaseHas('messages',['title'=>'Simulation','sent'=>0]);
  $this->postJson($p.'credentials',$compose)->assertOk()->assertJsonPath('simulated',true)->assertJsonPath('eligible_count',1);
  $this->assertDatabaseCount('password_reset_tokens',0);$this->assertSame($hash,$account->fresh()->password);
  $sms=$this->getJson($p.'sms?audience=parent')->assertOk()->json();$smsTarget=collect($sms['recipients'])->firstWhere('eligible',true)['ref'];
  $queued=$this->postJson($p.'sms',$body+['session_ref'=>$sms['session_ref'],'selection'=>[$smsTarget],'schedule_at'=>now()->addDay()->format('Y-m-d H:i:s')])->assertOk()->json('ref');
  DB::table('messages')->where('send_through','sms')->update(['schedule_date_time'=>now()->subMinute()]);
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.status','simulation-queued');
  $this->artisan('school:communicate-dispatch')->expectsOutput('0 due batches processed.')->assertSuccessful();
  $this->patchJson($p.'schedule?ref='.$queued,['confirmed'=>true,'dispatch'=>true])->assertOk();
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.status','simulated');
  $this->assertDatabaseHas('messages',['send_through'=>'sms','sent'=>0]);
  $switch=$this->postJson($p.'sms',$body+['session_ref'=>$sms['session_ref'],'selection'=>[$smsTarget],'schedule_at'=>now()->addDay()->format('Y-m-d H:i:s')])->assertOk()->json('ref');
  DB::table('messages')->where('send_through','sms')->update(['schedule_date_time'=>now()->subMinute()]);
  config(['communicate.simulation'=>false]);
  $this->artisan('school:communicate-dispatch')->expectsOutput('0 due batches processed.')->assertSuccessful();
  $this->patchJson($p.'schedule?ref='.$switch,['confirmed'=>true,'dispatch'=>true])->assertStatus(409);
  $this->getJson($p.'schedule')->assertOk()->assertJsonPath('rows.0.status','simulation-queued');
  Http::assertNothingSent();Mail::assertNothingSent();Notification::assertNothingSent();
 }

}
