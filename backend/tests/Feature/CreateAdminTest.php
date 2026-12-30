<?php

namespace Tests\Feature;

use App\Policies\AcademicPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CreateAdminTest extends SchoolTestCase
{
    private function createAdmin()
    {
        return $this->artisan('school:create-admin')
            ->expectsQuestion('Name', 'School Owner')
            ->expectsQuestion('Email', strtoupper($this->email))
            ->expectsQuestion('Date of birth (YYYY-MM-DD, required by staff schema)', '1990-01-01')
            ->expectsQuestion('Password (12–72 bytes)', $this->secret)
            ->expectsQuestion('Confirm password', $this->secret);
    }

    public function test_super_admin_session_and_revocation(): void
    {
        $this->createAdmin()->assertSuccessful();
        $user = DB::table('users')->sole();
        $this->assertSame($this->email, $user->email);
        $this->assertTrue(Hash::check($this->secret, $user->password));
        $this->assertDatabaseHas('staff', ['id' => $user->staff_id, 'is_active' => 1, 'password' => '']);
        $this->assertDatabaseHas('staff_roles', ['staff_id' => $user->staff_id, 'role_id' => 7, 'is_active' => 1]);
        $this->assertDatabaseHas('roles', ['id' => 7, 'is_active' => 1]);
        $this->artisan('school:create-admin')->assertFailed();
        $this->assertDatabaseCount('users', 1);
        $this->getJson('/api/dashboard')->assertUnauthorized();
        $this->carry($this->login()->assertOk()->assertJsonPath('permissions', ['*']));
        $this->getJson('/api/user')->assertJsonPath('role', 'Super Admin');
        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/permissions')->assertOk();
        DB::table('staff_roles')->where('role_id', 7)->update(['is_active' => 0]);
        $this->getJson('/api/dashboard')->assertUnauthorized();
        DB::table('staff_roles')->where('role_id', 7)->update(['is_active' => 1]);
        DB::table('roles')->where('id', 7)->update(['is_active' => 0]);
        $this->login()->assertUnauthorized();
    }

    public function test_authorized_sidebar_data_after_session_selection(): void
    {
        $this->createAdmin()->assertSuccessful();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/context', ['session_id' => DB::table('academic_sessions')->value('id')])->assertOk();
        $paths = ['students', 'students/options', 'students/attendance', 'permissions', 'notices', 'profile', 'dashboard'];
        foreach (array_keys(AcademicPolicy::MODULES) as $key) {
            $paths[] = 'academics/'.$key.'/options';
            // The promotions grid opens only after a class and target session are selected.
            if ($key !== 'promotions') {
                $paths[] = 'academics/'.$key;
            }
        }
        $catalog = file_get_contents(base_path('../frontend/src/app/(workspace)/office/OfficeCatalog.ts'));
        preg_match_all('~"((?:finance|exams|online-exams|lesson-plan|annual-calendar|download-center|homework|attendance|hr|communication|reports|alumni)/[a-z-]+)"~', $catalog, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach (array_merge($paths, $matches[1]) as $path) {
            $resource = match($path) {
                'exams/design-admitcard' => 'exams/templates/admitcard',
                'exams/design-marksheet' => 'exams/templates/marksheet',
                'reports/homework' => 'reports/homework/homework-summary',
                'reports/examination-rank' => 'reports/examination-rank',
                'reports/lesson-plan' => 'reports/lessons/syllabus-status',
                'reports/online-examinations' => 'reports/online-exams/online-result',
                'reports/library' => 'reports/resources/book-issue',
                'reports/inventory' => 'reports/resources/stock',
                'reports/transport' => 'reports/detail/transport',
                'reports/hostel' => 'reports/detail/hostel',
                'reports/alumni' => 'reports/detail/alumni',
                'reports/user-log' => 'reports/detail/user-log',
                'reports/finance' => 'reports/finance/balance-statement',
                'reports/student-information' => 'reports/student-information/student-register',
                'reports/human-resource' => 'reports/human-resource/staff',
                'reports/audit-trail' => 'reports/detail/audit-trail',
                default => str_starts_with($path, 'hr/') ? 'hr/workspace/'.substr($path,3) : (str_starts_with($path, 'communication/') ? 'communicate/workspace/'.substr($path,14) : $path),
            };
            $response = $this->getJson('/api/'.$resource);
            $this->assertSame(200, $response->status(), 'Super Admin could not load '.$path);
        }
    }

    public function test_conflicting_role_or_email_never_changes_accounts(): void
    {
        DB::table('roles')->where('id', 7)->update(['name' => 'Wrong role']);
        $this->artisan('school:create-admin')->assertFailed();
        $this->assertDatabaseCount('users', 0);
        DB::table('roles')->where('id', 7)->update(['name' => 'Super Admin']);
        $hash = Hash::make($this->secret);
        DB::table('users')->insert(['email' => $this->email, 'name' => 'Existing', 'password' => $hash]);
        $this->createAdmin()->assertFailed();
        $this->assertDatabaseHas('users', ['name' => 'Existing', 'password' => $hash]);
        $this->assertDatabaseCount('staff', 0);
        $this->assertDatabaseCount('staff_roles', 0);
        $this->assertDatabaseHas('roles', ['id' => 7, 'is_active' => 0]);
    }
}


