<?php

namespace Tests\Feature;

use App\Services\FeeReminderDeliveryProvider;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class EmailSettingTest extends SchoolTestCase
{
    public function test_all_legacy_engines_and_secure_single_configuration(): void
    {
        (require database_path('migrations/2026_12_30_000003_add_encrypted_email_credentials.php'))->up();
        $this->admin();
        $path = '/api/system-settings/email';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($path)->assertOk()->assertJsonCount(3, 'engines')
            ->assertJsonPath('secure_storage_ready', true)->assertJsonPath('can_edit', true)->json();
        $smtp = ['smtp_email' => 'school@example.test', 'smtp_username' => 'qa-user', 'smtp_password' => 'qa-password-secret', 'smtp_server' => 'mail.example.test', 'smtp_port' => '587', 'ssl_tls' => 'tls', 'smtp_auth' => 'true'];
        $payload = ['confirmed' => true, 'engine' => 'smtp', 'revision' => $initial['revision'], 'values' => $smtp];
        $this->patchJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['values' => array_replace($smtp, ['smtp_port' => '99999'])]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['values' => $smtp + ['unexpected' => 'no']]))->assertUnprocessable();
        $this->patchJson($path, $payload)->assertOk();
        $row = DB::table('email_config')->first();
        $this->assertNull($row->smtp_password);
        $this->assertSame('qa-password-secret', json_decode(Crypt::decryptString($row->encrypted_credentials), true)['smtp_password']);
        $this->patchJson($path, $payload)->assertConflict();
        $response = $this->getJson($path)->assertOk()->assertJsonPath('engine', 'smtp')->assertJsonPath('secrets_configured.smtp_password', true);
        $this->assertStringNotContainsString('qa-password-secret', $response->getContent());
        $this->patchJson($path, array_replace($payload, ['revision' => $response->json('revision'), 'values' => array_replace($smtp, ['smtp_password' => '', 'smtp_port' => '465', 'ssl_tls' => 'ssl'])]))->assertOk();
        $this->assertSame('qa-password-secret', json_decode(Crypt::decryptString(DB::table('email_config')->value('encrypted_credentials')), true)['smtp_password']);

        $revision = $this->getJson($path)->assertOk()->json('revision');
        $ses = ['smtp_username' => 'school@example.test', 'api_key' => 'qa-access-key', 'api_secret' => 'qa-secret-key', 'region' => 'ap-south-1'];
        $this->patchJson($path, ['confirmed' => true, 'engine' => 'aws_ses', 'revision' => $revision, 'values' => $ses])->assertOk();
        $this->assertSame(1, DB::table('email_config')->count());
        $this->assertDatabaseHas('email_config', ['email_type' => 'aws_ses', 'api_key' => null, 'api_secret' => null, 'region' => 'ap-south-1']);
        $response = $this->getJson($path)->assertOk()->assertJsonPath('secrets_configured.api_secret', true);
        $this->assertStringNotContainsString('qa-secret-key', $response->getContent());
        $this->assertStringNotContainsString('qa-access-key', $response->getContent());
        $this->patchJson($path, ['confirmed' => true, 'engine' => 'sendmail', 'revision' => $response->json('revision'), 'values' => []])->assertOk();
        $this->assertDatabaseHas('email_config', ['email_type' => 'sendmail', 'smtp_password' => null, 'region' => null]);
        $this->assertSame([], json_decode(Crypt::decryptString(DB::table('email_config')->value('encrypted_credentials')), true));
    }

    public function test_local_simulation_and_explicit_live_transport_gate(): void
    {
        Mail::fake();
        config(['communicate.simulation' => true, 'communicate.enabled' => false]);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $path = '/api/system-settings/email/test';
        $this->postJson($path, ['confirmed' => false, 'email' => 'qa@example.test'])->assertUnprocessable();
        $this->postJson($path, ['confirmed' => true, 'email' => 'invalid'])->assertUnprocessable();
        $this->postJson($path, ['confirmed' => true, 'email' => 'qa@example.test'])->assertOk()->assertJsonPath('status', 'simulated');
        Mail::assertNothingSent();
        // Rate limit counts invalid requests too; exercise live branch in a separate fixture.
    }

    public function test_live_test_uses_only_configured_transport_and_selected_recipient(): void
    {
        config(['communicate.simulation' => false, 'communicate.enabled' => true]);
        $this->mock(FeeReminderDeliveryProvider::class, function ($mock) {
            $mock->shouldReceive('channels')->andReturn(['email' => ['ready' => true, 'reason' => 'Test only']]);
            $mock->shouldReceive('deliver')->once()->with('email', 'qa@example.test', 'Smart School email test', 'Test message from Smart School.')->andReturn(['status' => 'accepted']);
        });
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/system-settings/email/test', ['confirmed' => true, 'email' => 'qa@example.test'])->assertOk()->assertJsonPath('status', 'accepted');
    }
}
