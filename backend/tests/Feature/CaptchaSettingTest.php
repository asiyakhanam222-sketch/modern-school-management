<?php

namespace Tests\Feature;

use App\Services\LoginChallenge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CaptchaSettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/captcha';

    public function test_changes_reach_login_verification_and_public_forms_are_protected(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(5, 'rows');
        $payload = ['code' => 'login', 'enabled' => true, 'confirmed' => true];
        $this->patchJson(self::PATH, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        if (! extension_loaded('gd')) {
            $this->patchJson(self::PATH, $payload)->assertUnprocessable();
            $this->patchJson(self::PATH, array_replace($payload, ['code' => 'admission']))->assertUnprocessable();

            return;
        }
        $this->patchJson(self::PATH, $payload)->assertOk();
        DB::table('front_cms_settings')->insert(['is_active_front_cms' => 1]);
        foreach (['complain', 'contact_us'] as $purpose) {
            $this->patchJson(self::PATH, array_replace($payload, ['code' => $purpose]))->assertOk();
            $this->assertDatabaseHas('captcha', ['name' => $purpose, 'status' => 1]);
            DB::table('front_cms_pages')->insert(['title' => $purpose, 'slug' => $purpose, 'description' => '[form-builder:'.$purpose.']', 'publish' => 1]);
            $form = $this->getJson('/api/public-school/form?slug='.$purpose.'&form='.$purpose)->assertOk();
            $this->assertStringStartsWith('data:image/png;base64,', $form->json('captcha'));
            $this->postJson('/api/public-school/form', ['slug' => $purpose, 'form' => $purpose, 'nonce' => $form->json('nonce'), 'name' => 'QA', 'email' => 'qa@example.test', 'subject' => 'QA', 'contact_no' => '1234567890', 'confirmed' => true, 'captcha' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        }
        $this->patchJson(self::PATH, array_replace($payload, ['code' => 'admission']))->assertOk();
        $this->assertDatabaseHas('captcha', ['name' => 'admission', 'status' => 1]);
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['online_admission' => 1, 'online_admission_payment' => 'no']);
        $admissionImage = $this->getJson('/api/public-admission')->assertOk()->json('captcha');
        $this->assertStringStartsWith('data:image/png;base64,', $admissionImage);
        $this->postJson('/api/public-admission/draft', ['captcha' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $staff = $this->getJson('/api/login-challenge?portal=staff')->assertOk()->json('image');
        $this->assertStringStartsWith('data:image/png;base64,', $staff);
        $this->getJson('/api/login-challenge?portal=student')->assertOk()->assertJsonPath('image', null);
        $this->patchJson(self::PATH, array_replace($payload, ['code' => 'userlogin']))->assertOk();
        foreach (['student', 'parent'] as $portal) {
            $image = $this->getJson('/api/login-challenge?portal='.$portal)->assertOk()->json('image');
            $this->assertStringStartsWith('data:image/png;base64,', $image);
        }
        $challenge = app(LoginChallenge::class);
        foreach (['staff', 'student', 'parent'] as $portal) {
            $request = Request::create('/api/login', 'POST');
            $request->setLaravelSession(app('session.store'));
            try {
                $challenge->verify($request, $portal);
                $this->fail('Missing CAPTCHA accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('captcha', $exception->errors());
            }
        }
        $this->patchJson(self::PATH, array_replace($payload, ['enabled' => false]))->assertOk();
        $this->patchJson(self::PATH, array_replace($payload, ['code' => 'userlogin', 'enabled' => false]))->assertOk();
        $this->getJson('/api/login-challenge?portal=staff')->assertOk()->assertJsonPath('image', null);
        $this->getJson('/api/login-challenge?portal=parent')->assertOk()->assertJsonPath('image', null);
        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->patchJson(self::PATH, $payload)->assertForbidden();
    }
}
