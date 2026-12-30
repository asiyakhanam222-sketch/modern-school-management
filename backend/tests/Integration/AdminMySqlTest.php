<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Explicit integration run only. Connection-local copies disappear on disconnect.
class AdminMySqlTest extends TestCase
{
    public function test_admin_and_database_session_on_local_mysql(): void
    {
        $connection = config('database.connections.mysql');
        $this->assertTrue(app()->environment('testing'));
        $this->assertContains($connection['host'], ['127.0.0.1', 'localhost']);
        $prefix = 'admincheck_'.bin2hex(random_bytes(6)).'_';
        config(['database.connections.admincheck' => array_replace($connection, [
            'url' => null, 'database' => 'smart_school_modern', 'prefix' => $prefix,
        ]), 'session.driver' => 'database', 'session.connection' => 'admincheck']);
        DB::setDefaultConnection('admincheck');
        $db = DB::connection();
        $this->assertSame($prefix, $db->getTablePrefix());
        $this->assertSame('smart_school_modern', $db->selectOne('select database() as db_name')->db_name);
        $references = ['roles', 'permission_group', 'permission_category', 'roles_permissions', 'academic_sessions', 'languages', 'captcha'];
        foreach ([...$references, 'staff', 'staff_roles', 'users', 'sessions', 'userlog', 'sch_settings', 'class_sections', 'classes', 'sections', 'student_session', 'students', 'student_attendences', 'attendence_type', 'student_fees_deposite', 'student_fees_master', 'permission_student', 'fee_groups', 'exam_groups', 'send_notification', 'notification_roles', 'department', 'staff_designation'] as $table) {
            $db->statement("CREATE TEMPORARY TABLE {$prefix}{$table} LIKE {$table}");
            if (in_array($table, $references, true)) {
                $db->statement("INSERT INTO {$prefix}{$table} SELECT * FROM {$table}");
            }
        }
        $password = bin2hex(random_bytes(20));
        $email = 'owner@example.test';
        $this->artisan('school:create-admin')
            ->expectsQuestion('Name', 'Owner')
            ->expectsQuestion('Email', $email)
            ->expectsQuestion('Date of birth (YYYY-MM-DD, required by staff schema)', '1990-01-01')
            ->expectsQuestion('Password (12–72 bytes)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();
        $this->withHeader('Origin', 'http://localhost:3000')->withCredentials();
        $this->getJson('/api/dashboard')->assertUnauthorized();
        $response = $this->postJson('/api/login', ['login' => $email, 'password' => $password, 'portal' => 'staff'])
            ->assertOk()->assertJsonPath('role', 'Super Admin')->assertJsonPath('permissions', ['*']);
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        Auth::forgetGuards();
        app('session.store')->flush();
        $this->getJson('/api/user')->assertOk()->assertJsonPath('email', $email);
        $this->getJson('/api/sessions')->assertJsonPath('0.current', true);
        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/roles')->assertOk();
        $this->getJson('/api/academics/context')->assertJsonPath('can_switch', true);
        $this->postJson('/api/academics/context', ['session_id' => DB::table('academic_sessions')->value('id')])->assertOk();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('enrollment', 0);
        foreach (['profile', 'permissions', 'students', 'academics/classes', 'finance/groups', 'exams/groups', 'hr/staff', 'communication/announcements', 'reports/students'] as $path) {
            $this->getJson('/api/'.$path)->assertOk();
        }
        $this->postJson('/api/logout')->assertOk();
        Auth::forgetGuards();
        app('session.store')->flush();
        $this->getJson('/api/dashboard')->assertUnauthorized();
    }
}
