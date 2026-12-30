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

abstract class SchoolTestCase extends TestCase
{
    protected string $secret;

    protected string $email = 'admin@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Isolated SQLite only');
        }
        (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
        $tables = json_decode(file_get_contents(base_path('../docs/database-schema.json')), true)['tables'];
        foreach ($tables as $t) {
            $name = ['sessions' => 'academic_sessions', 'users' => 'portal_users'][$t['name']] ?? $t['name'];
            $cols = [];
            foreach ($t['columns'] as $c) {
                $key = $c['name'];
                $kind = str_starts_with(strtolower($c['type']), 'int') ? 'INTEGER' : 'TEXT';
                $required = $name === 'staff' && ! $c['nullable'] && is_null($c['default']);
                $cols[] = '"'.$key.'" '.($key === 'id' ? 'INTEGER PRIMARY KEY' : $kind.($required ? ' NOT NULL' : ''));
            }
            DB::statement('CREATE TABLE "'.$name.'" ('.implode(',', $cols).')');
        }
        (require database_path('migrations/2026_12_24_000001_link_school_identities.php'))->up();
        (require database_path('migrations/2026_12_25_000001_create_student_subject_groups_table.php'))->up();
        (require database_path('migrations/2026_12_29_000001_create_onlineexam_attempt_states.php'))->up();
        (require database_path('migrations/2026_12_30_000001_seed_default_holiday_types.php'))->up();
        $this->seed(SchoolAccessSeeder::class);
        $this->secret = bin2hex(random_bytes(14));
        $this->withHeader('Origin', 'http://localhost:3000')->withCredentials();
    }

    protected function admin(): void
    {
        $this->artisan('school:first-admin')->expectsQuestion('Name', 'QA')->expectsQuestion('Email', $this->email)->expectsQuestion('Date of birth (YYYY-MM-DD, required by staff schema)', '1990-01-01')->expectsQuestion('Password (12–72 bytes)', $this->secret)->expectsQuestion('Confirm password', $this->secret)->assertSuccessful();
        $this->artisan('school:first-admin')->assertFailed();
    }

    protected function login($login = null, $portal = 'staff', $pass = null)
    {
        return $this->postJson('/api/login', ['login' => $login ?? $this->email, 'portal' => $portal, 'password' => $pass ?? $this->secret]);
    }

    protected function carry($response): void
    {
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
        Auth::forgetGuards();
        app('session.store')->flush();
    }

}
