<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\SchoolAccessSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SchoolAuthTest extends SchoolTestCase {    public function test_seed_and_admin_session(): void
    {
        $this->seed(SchoolAccessSeeder::class);
        foreach (json_decode(file_get_contents(database_path('seeders/reference.json')), true) as $t => $rows) {
            // Notification templates are deliberately initialized only by an authorized admin.
            $this->assertDatabaseCount($t, $t === 'notification_setting' ? 0 : count($rows));
        }
        $this->admin();
        $this->getJson('/api/user')->assertUnauthorized();
        $this->carry($this->login()->assertOk()->assertJsonPath('role', 'Super Admin')->assertJsonMissingPath('password'));
        $this->getJson('/api/roles')->assertOk()->assertJsonCount(6);
        $this->getJson('/api/permissions')->assertOk()->assertJsonCount(244, 'categories');
        $this->patchJson('/api/profile', ['name' => 'Updated', 'staff_id' => 42])->assertOk()->assertJsonPath('name', 'Updated');
        $this->getJson('/api/profile/activity')->assertOk()->assertJsonCount(1, 'data');
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_reject_password_status_and_limit(): void
    {
        $this->admin();
        $this->login(pass: bin2hex(random_bytes(8)))->assertUnauthorized();
        DB::table('staff')->update(['is_active' => 0]);
        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertUnauthorized();
        }
        $this->login()->assertStatus(429);
    }

    public function test_teacher_revocation(): void
    {
        $this->admin();
        DB::table('staff_roles')->update(['role_id' => 2]);
        $this->carry($this->login()->assertOk()->assertJsonPath('role', 'Teacher'));
        $this->getJson('/api/roles')->assertForbidden();
        DB::table('staff')->update(['is_active' => 0]);
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_password_change_and_recovery(): void
    {
        Notification::fake();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $new = bin2hex(random_bytes(16));
        $this->carry($this->postJson('/api/change-password', ['current_password' => $this->secret, 'password' => $new, 'password_confirmation' => $new])->assertOk());
        $this->assertTrue(Hash::check($new, User::first()->password));
        $this->getJson('/api/user')->assertOk();
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->login()->assertUnauthorized();
        $this->postJson('/api/forgot-password', ['email' => $this->email])->assertOk();
        $notice = Notification::sent(User::first(), ResetPassword::class)->first();
        $this->assertStringStartsWith(config('school.frontend').'/reset-password#token=', $notice->toMail(User::first())->actionUrl);
        $data = ['email' => $this->email, 'token' => $notice->token, 'password' => $this->secret, 'password_confirmation' => $this->secret];
        $this->postJson('/api/reset-password', $data)->assertOk();
        $this->postJson('/api/reset-password', $data)->assertUnprocessable();
        $this->login()->assertOk();
    }

    public function test_portal_scope(): void
    {
        DB::table('students')->insert(['id' => 17, 'parent_id' => 4, 'firstname' => 'QA', 'is_active' => 'yes']);
        foreach (['student' => 3, 'parent' => 4] as $portal => $id) {
            DB::table('portal_users')->insert(['id' => $id, 'user_id' => 17, 'username' => $portal, 'role' => $portal, 'is_active' => 'yes']);
            $u = new User;
            $u->portal_user_id = $id;
            $u->email = $portal.'@example.test';
            $u->password = Hash::make($this->secret);
            $u->name = $portal;
            $u->save();
            $this->carry($this->login($portal, $portal)->assertOk()->assertJsonPath('portal', $portal));
            $this->getJson('/api/login-activity')->assertForbidden();
            $this->postJson('/api/profile/child', ['student_id' => 91])->assertForbidden();
            if ($portal === 'parent') {
                $this->postJson('/api/profile/child', ['student_id' => 17])->assertOk();
            }
            $this->carry($this->postJson('/api/logout')->assertOk());
        }
    }

    public function test_expired_session(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 2]);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->carry($this->getJson('/api/sessions')->assertOk()->assertJsonCount(1));
        $this->travel(5)->minutes();
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_admin_permissions_are_rechecked(): void
    {
        $this->admin();
        DB::table('staff_roles')->update(['role_id' => 1]);
        $this->carry($this->login()->assertOk()->assertJsonPath('role', 'Admin'));
        $this->getJson('/api/roles')->assertForbidden();
        $this->getJson('/api/login-activity')->assertOk();
        DB::table('roles_permissions')->where('role_id', 1)->where('perm_cat_id', 177)->update(['can_view' => 0]);
        $this->getJson('/api/login-activity')->assertForbidden();
    }

    public function test_portal_provisioning_and_disabled_panel(): void
    {
        DB::table('students')->insert(['id' => 19, 'firstname' => 'QA', 'admission_no' => 'test-admission', 'is_active' => 'yes']);
        DB::table('portal_users')->insert(['id' => 5, 'user_id' => 19, 'username' => 'student', 'role' => 'student', 'is_active' => 'yes']);
        DB::table('sch_settings')->insert(['student_panel_login' => 1, 'student_login' => json_encode(['admission_no'])]);
        $this->artisan('school:link-account student 5')->expectsQuestion('Display name', 'QA')->expectsQuestion('Verified recovery email', 'qa@example.test')->expectsQuestion('New password', $this->secret)->expectsQuestion('Confirm password', $this->secret)->expectsConfirmation('Link this verified student account #5?', 'yes')->assertSuccessful();
        $this->carry($this->login('test-admission', 'student')->assertOk());
        DB::table('sch_settings')->update(['student_panel_login' => 0]);
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_invalid_login_payload(): void
    {
        $this->postJson('/api/login', ['portal' => 'other', 'login' => []])->assertUnprocessable();
    }

    public function test_required_captcha_and_second_factor_guard(): void
    {
        $this->admin();
        DB::table('captcha')->where('name', 'login')->update(['status' => 1]);
        $this->carry($this->getJson('/api/login-challenge?portal=staff')->assertOk()->assertJsonStructure(['image']));
        $this->login()->assertUnprocessable()->assertJsonValidationErrors('captcha');
        DB::table('permission_group')->insert(['short_code' => 'google_authenticator', 'is_active' => 1]);
        $this->login()->assertStatus(503);
    }

    public function test_other_session_revocation_and_password_validation(): void
    {
        config(['session.driver' => 'database']);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $other = bin2hex(random_bytes(20));
        DB::table('sessions')->insert(['id' => $other, 'user_id' => User::first()->id, 'last_activity' => now()->timestamp, 'payload' => '']);
        $this->getJson('/api/sessions')->assertOk()->assertJsonCount(2);
        $this->postJson('/api/sessions/revoke-others')->assertOk();
        $this->getJson('/api/sessions')->assertJsonCount(1)->assertJsonPath('0.current', true);
        $this->postJson('/api/change-password', ['current_password' => $this->secret, 'password' => 'short'])->assertUnprocessable();
        $this->patchJson('/api/profile', ['name' => ''])->assertUnprocessable();
    }
}
