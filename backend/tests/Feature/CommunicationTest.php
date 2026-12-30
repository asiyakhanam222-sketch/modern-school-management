<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class CommunicationTest extends SchoolTestCase
{
    public function test_announcements_and_contact(): void
    {
        // Exercise the legacy confirmation and transport branches through fake providers,
        // independently of the developer's local communication simulation setting.
        config(['communicate.simulation' => false, 'communicate.enabled' => false, 'communicate.schedule_enabled' => false]);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        $base = '/api/communication/';
        $notice = ['title' => 'Sports', 'message' => 'Join us', 'publish_date' => today()->toDateString(), 'visible_parent' => 'yes', 'visible_student' => 'no', 'visible_staff' => 'yes'];
        $id = $this->postJson($base.'announcements', $notice)->assertCreated()->json('id');
        $this->getJson('/api/notices')->assertJsonPath('data.0.message', 'Join us');
        $this->patchJson($base.'announcements/'.$id, ['visible_staff' => 'no'] + $notice)->assertOk();
        $this->getJson('/api/notices')->assertJsonCount(0, 'data');
        $this->deleteJson($base.'announcements/'.$id)->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        $this->postJson('/api/students', ['session_id' => 22, 'firstname' => 'Student', 'admission_no' => 'A01', 'class_section_id' => 1, 'guardian_name' => 'Parent', 'guardian_email' => 'parent@example.test', 'guardian_phone' => '9999999999'])->assertCreated();
        Http::preventStrayRequests();
        config(['services.school_sms' => ['endpoint' => 'https://sms.example.test/send', 'token' => 'test']]);
        Http::fake(['sms.example.test/*' => Http::sequence()->push(['accepted' => true])->pushStatus(500)]);
        $data = ['recipient' => 1, '_session' => 22, 'title' => 'Sports', 'message' => 'Join us'];
        $target = $this->getJson($base.'sms')->assertOk()->json('choices.parents.1');
        $this->postJson($base.'sms', $data)->assertConflict();
        $this->postJson($base.'sms', ['confirmed' => $target] + $data)->assertCreated();
        $this->postJson($base.'sms', ['confirmed' => $target] + $data)->assertStatus(502);
        $target = $this->getJson($base.'email')->assertOk()->json('choices.parents.1');
        config(['mail.default' => 'smtp']);
        Mail::shouldReceive('raw')->once()->andReturn(true);
        $this->postJson($base.'email', ['confirmed' => $target] + $data)->assertCreated();
        $this->getJson($base.'history')->assertOk()->assertJsonCount(3, 'rows')->assertJsonPath('rows.1.Status', 'Not confirmed');
    }
}
