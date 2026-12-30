<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class NotificationSettingTest extends SchoolTestCase
{
    public function test_legacy_catalog_can_be_initialized_and_edited_without_sending_messages(): void
    {
        Mail::fake();
        Notification::fake();
        $this->admin();
        $path = '/api/system-settings/notifications';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->getJson($path)->assertOk()->assertJsonPath('missing_count', 21)
            ->assertJsonCount(21, 'missing_events')->assertJsonCount(0, 'rows');
        $this->postJson($path.'/initialize', ['confirmed' => false])->assertUnprocessable();
        $this->assertDatabaseCount('notification_setting', 0);
        $this->postJson($path.'/initialize', ['confirmed' => true])->assertOk();
        $this->assertDatabaseCount('notification_setting', 21);
        $this->assertSame(0, DB::table('notification_setting')->where('is_mail', 1)->orWhere('is_sms', 1)->orWhere('is_notification', 1)->orWhere('is_whatsapp', 1)->count());
        $this->postJson($path.'/initialize', ['confirmed' => true])->assertOk();
        $this->assertDatabaseCount('notification_setting', 21);
        $rows = collect($this->getJson($path)->assertOk()->assertJsonPath('missing_count', 0)->assertJsonCount(21, 'rows')->json('rows'));
        $fee = $rows->firstWhere('type', 'fees_reminder');
        $credential = $rows->firstWhere('type', 'student_login_credential');
        $this->assertNotNull($fee);
        $this->assertNotNull($credential);
        $this->assertStringNotContainsString('{{password}}', $credential['template']);
        $this->assertArrayNotHasKey('id', $fee);
        $change = ['ref' => $fee['ref'], 'revision' => $fee['revision'], 'flags' => ['is_mail' => true]];
        $this->patchJson($path, ['confirmed' => false, 'rows' => [$change]])->assertUnprocessable();
        $this->patchJson($path, ['confirmed' => true, 'rows' => [array_replace($change, ['ref' => '1'])]])->assertNotFound();
        $this->patchJson($path, ['confirmed' => true, 'rows' => [array_replace($change, ['flags' => ['unknown' => true]])]])->assertUnprocessable();
        $this->patchJson($path, ['confirmed' => true, 'rows' => [['ref' => $credential['ref'], 'revision' => $credential['revision'], 'flags' => ['is_mail' => true]]]])->assertUnprocessable();
        $this->patchJson($path, ['confirmed' => true, 'rows' => [$change]])->assertOk();
        $this->assertDatabaseHas('notification_setting', ['type' => 'fees_reminder', 'is_mail' => 1]);
        $this->patchJson($path, ['confirmed' => true, 'rows' => [$change]])->assertConflict();
        $fee = collect($this->getJson($path)->assertOk()->json('rows'))->firstWhere('type', 'fees_reminder');
        $template = ['confirmed' => true, 'ref' => $fee['ref'], 'revision' => $fee['revision'], 'subject' => 'Fee reminder updated', 'template' => 'Dear {{student_name}}, please check your outstanding fees.', 'template_id' => 'test-template'];
        $this->patchJson($path.'/template', array_replace($template, ['template' => '{{password}}']))->assertUnprocessable();
        $this->patchJson($path.'/template', array_replace($template, ['template' => '<script>alert(1)</script>']))->assertUnprocessable();
        $this->patchJson($path.'/template', $template)->assertOk();
        $this->assertDatabaseHas('notification_setting', ['type' => 'fees_reminder', 'subject' => 'Fee reminder updated', 'template_id' => 'test-template']);
        $this->patchJson($path.'/template', $template)->assertConflict();
        $this->postJson($path.'/initialize', ['confirmed' => true])->assertOk();
        $this->assertDatabaseHas('notification_setting', ['type' => 'fees_reminder', 'subject' => 'Fee reminder updated', 'is_mail' => 1]);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}
