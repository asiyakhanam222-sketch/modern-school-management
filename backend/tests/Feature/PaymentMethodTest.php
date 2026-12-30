<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PaymentMethodTest extends SchoolTestCase
{
    public function test_all_27_legacy_gateways_save_credentials_and_charge_without_payment(): void
    {
        (require database_path('migrations/2026_12_30_000004_add_encrypted_payment_credentials.php'))->up();
        Http::fake();
        $this->admin();
        $path = '/api/system-settings/payment-methods';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($path)->assertOk()->assertJsonCount(27, 'providers')
            ->assertJsonPath('secure_storage_ready', true)->assertJsonPath('can_edit', true)->json();
        foreach ($initial['providers'] as $gateway) {
            $values = [];
            foreach ($gateway['fields'] as $field) {
                $values[$field['name']] = $field['name'] === 'api_email' ? 'merchant@example.test' : 'qa-'.$gateway['type'].'-'.$field['name'];
            }
            $this->patchJson($path, [
                'confirmed' => true, 'type' => $gateway['type'], 'revision' => $gateway['revision'],
                'values' => $values, 'charge_type' => 'percentage', 'charge_value' => '1.25',
            ])->assertOk();
            $stored = DB::table('payment_settings')->where('payment_type', $gateway['type'])->first();
            $this->assertSame('no', $stored->is_active);
            $this->assertSame('1.25', $stored->charge_value);
            $this->assertSame(0, (int) $stored->gateway_mode);
            $encrypted = json_decode(Crypt::decryptString($stored->encrypted_credentials), true);
            foreach ($gateway['fields'] as $field) {
                if ($field['secret']) {
                    $this->assertSame('', $stored->{$field['name']});
                    $this->assertSame($values[$field['name']], $encrypted[$field['name']]);
                } else {
                    $this->assertSame($values[$field['name']], $stored->{$field['name']});
                }
            }
        }
        $response = $this->getJson($path)->assertOk();
        $this->assertStringNotContainsString('qa-razorpay-api_secret_key', $response->getContent());
        $this->assertStringNotContainsString('merchant@example.test', $response->getContent());
        $this->assertSame(27, collect($response->json('providers'))->where('complete', true)->count());

        $razorpay = collect($response->json('providers'))->firstWhere('type', 'razorpay');
        $payload = [
            'confirmed' => true, 'type' => 'razorpay', 'revision' => $razorpay['revision'],
            'values' => ['api_publishable_key' => '', 'api_secret_key' => ''],
            'charge_type' => 'fix', 'charge_value' => '12.50',
        ];
        $this->patchJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['charge_type' => 'percentage', 'charge_value' => '101']))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['charge_value' => '-1']))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['values' => $payload['values'] + ['unexpected' => 'no']]))->assertUnprocessable();
        $this->patchJson($path, $payload)->assertOk();
        $this->patchJson($path, $payload)->assertConflict();
        $this->assertSame('qa-razorpay-api_secret_key', json_decode(Crypt::decryptString(DB::table('payment_settings')->where('payment_type', 'razorpay')->value('encrypted_credentials')), true)['api_secret_key']);
        $this->assertDatabaseHas('payment_settings', ['payment_type' => 'razorpay', 'charge_type' => 'fix', 'charge_value' => '12.50']);

        $revision = $this->getJson($path)->assertOk()->json('revision');
        $this->patchJson($path.'/select', ['confirmed' => true, 'type' => 'razorpay', 'revision' => $revision])->assertOk();
        $this->patchJson($path.'/select', ['confirmed' => true, 'type' => 'stripe', 'revision' => $revision])->assertConflict();
        $revision = $this->getJson($path)->assertOk()->json('revision');
        $this->patchJson($path.'/select', ['confirmed' => true, 'type' => 'stripe', 'revision' => $revision])->assertOk();
        $this->assertSame(1, DB::table('payment_settings')->where('is_active', 'yes')->count());
        $this->assertDatabaseHas('payment_settings', ['payment_type' => 'stripe', 'is_active' => 'yes']);
        $revision = $this->getJson($path)->assertOk()->json('revision');
        $this->patchJson($path.'/select', ['confirmed' => true, 'type' => 'none', 'revision' => $revision])->assertOk();
        $this->assertSame(0, DB::table('payment_settings')->where('is_active', 'yes')->count());
        Http::assertNothingSent();
    }

    public function test_unconfigured_gateway_cannot_be_selected(): void
    {
        (require database_path('migrations/2026_12_30_000004_add_encrypted_payment_credentials.php'))->up();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $path = '/api/system-settings/payment-methods';
        $revision = $this->getJson($path)->assertOk()->json('revision');
        $this->patchJson($path.'/select', ['confirmed' => true, 'type' => 'stripe', 'revision' => $revision])->assertUnprocessable();
        $this->assertSame(0, DB::table('payment_settings')->count());
    }
}
