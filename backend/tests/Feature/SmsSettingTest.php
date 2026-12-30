<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SmsSettingTest extends SchoolTestCase
{
    public function test_legacy_gateway_fields_are_saved_securely_and_only_one_gateway_is_selected(): void
    {
        (require database_path('migrations/2026_12_30_000002_add_encrypted_sms_credentials.php'))->up();
        $this->admin();
        $path = '/api/system-settings/sms';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($path)->assertOk()->assertJsonCount(12, 'providers')
            ->assertJsonPath('secure_storage_ready', true)->assertJsonPath('can_edit', true)->json();
        $provider = collect($initial['providers'])->firstWhere('type', 'twilio');
        $this->assertSame(['api_id', 'password', 'contact'], array_column($provider['fields'], 'name'));
        $payload = ['confirmed' => true, 'type' => 'twilio', 'revision' => $provider['revision'], 'status' => 'enabled', 'values' => ['api_id' => 'QA-ACCOUNT', 'password' => 'QA-TOKEN', 'contact' => '+919876543210']];
        $this->patchJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['values' => ['contact' => '+919876543210']]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['values' => $payload['values'] + ['unexpected' => 'bad']]))->assertUnprocessable();
        $this->patchJson($path, $payload)->assertOk();
        $stored = DB::table('sms_config')->where('type', 'twilio')->first();
        $this->assertSame('', $stored->api_id);
        $this->assertSame('', $stored->password);
        $this->assertSame(['api_id' => 'QA-ACCOUNT', 'password' => 'QA-TOKEN'], json_decode(Crypt::decryptString($stored->encrypted_credentials), true));
        $this->patchJson($path, $payload)->assertConflict();
        $response = $this->getJson($path)->assertOk();
        $this->assertStringNotContainsString('QA-TOKEN', $response->getContent());
        $this->assertStringNotContainsString('QA-ACCOUNT', $response->getContent());
        $twilio = collect($response->json('providers'))->firstWhere('type', 'twilio');
        $this->assertTrue($twilio['fields'][0]['configured']);
        $this->assertSame('', $twilio['fields'][0]['value']);
        $this->patchJson($path, array_replace($payload, ['revision' => $twilio['revision'], 'values' => ['api_id' => '', 'password' => '', 'contact' => '+919876543211']]))->assertOk();
        $this->assertSame('QA-TOKEN', json_decode(Crypt::decryptString(DB::table('sms_config')->where('type', 'twilio')->value('encrypted_credentials')), true)['password']);
        $custom = collect($this->getJson($path)->assertOk()->json('providers'))->firstWhere('type', 'custom');
        $this->patchJson($path, ['confirmed' => true, 'type' => 'custom', 'revision' => $custom['revision'], 'status' => 'enabled', 'values' => ['name' => 'QA gateway']])->assertOk();
        $this->assertDatabaseHas('sms_config', ['type' => 'custom', 'name' => 'QA gateway', 'is_active' => 'enabled']);
        $this->assertDatabaseHas('sms_config', ['type' => 'twilio', 'is_active' => 'disabled']);
        $this->assertSame(1, DB::table('sms_config')->where('is_active', 'enabled')->count());

        $egypt = collect($this->getJson($path)->assertOk()->json('providers'))->firstWhere('type', 'smseg');
        $this->patchJson($path, ['confirmed' => true, 'type' => 'smseg', 'revision' => $egypt['revision'], 'status' => 'disabled', 'values' => ['username' => 'qa', 'password' => 'secret', 'senderid' => 'qa', 'url' => 'https://unrelated.example.test/']])->assertUnprocessable();
    }

    public function test_sms_test_requires_confirmation_and_simulates_without_network(): void
    {
        (require database_path('migrations/2026_12_30_000002_add_encrypted_sms_credentials.php'))->up();
        Http::fake();
        config(['communicate.simulation' => true, 'communicate.enabled' => false]);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $path = '/api/system-settings/sms/test';
        $this->postJson($path, ['mobile' => '+919876543210', 'confirmed' => false])->assertUnprocessable();
        $this->postJson($path, ['mobile' => '123', 'confirmed' => true])->assertUnprocessable();
        $this->postJson($path, ['mobile' => '+919876543210', 'confirmed' => true])->assertOk()->assertJsonPath('status', 'simulated');
        Http::assertNothingSent();
    }

    public function test_live_gateway_test_only_sends_to_explicit_number_and_requires_provider_acceptance(): void
    {
        (require database_path('migrations/2026_12_30_000002_add_encrypted_sms_credentials.php'))->up();
        Http::preventStrayRequests();
        Http::fake(['https://sms.example.test/send' => Http::response(['accepted' => true], 200)]);
        config(['communicate.simulation' => false, 'communicate.enabled' => true, 'services.school_sms.endpoint' => 'https://sms.example.test/send', 'services.school_sms.token' => 'test']);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/system-settings/sms/test', ['mobile' => '+919876543210', 'confirmed' => true])->assertOk()->assertJsonPath('status', 'accepted');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === '+919876543210' && $request->hasHeader('Authorization', 'Bearer test'));
    }
}
