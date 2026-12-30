<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemUpdateTest extends SchoolTestCase
{
    public function test_update_screen_reports_real_diagnostics_without_executing_updates(): void
    {
        $this->admin();
        $path = '/api/system-settings/system-update';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->getJson($path)->assertOk()
            ->assertJsonPath('php', PHP_VERSION)
            ->assertJsonPath('framework', app()->version())
            ->assertJsonPath('database_driver', 'sqlite')
            ->assertJsonPath('legacy_auto_update_supported', false)
            ->assertJsonPath('remote_release_checked', false)
            ->assertJsonCount(9, 'extensions')
            ->assertJsonMissingPath('database_password');
        $migrationTable = config('database.migrations.table', 'migrations');
        if (! Schema::hasTable($migrationTable)) {
            Schema::create($migrationTable, function (Blueprint $table) {
                $table->id();
                $table->string('migration');
                $table->integer('batch');
            });
        } elseif (! Schema::hasColumn($migrationTable, 'migration')) {
            Schema::table($migrationTable, function (Blueprint $table) {
                $table->string('migration')->nullable();
                $table->integer('batch')->nullable();
            });
        }
        $files = glob(database_path('migrations/*.php'));
        $this->assertNotEmpty($files);
        $file = pathinfo($files[0], PATHINFO_FILENAME);
        DB::table($migrationTable)->insert(['migration' => $file, 'batch' => 1]);
        $before = DB::table($migrationTable)->count();
        $data = $this->getJson($path)->assertOk()->assertJsonPath('migration_repository', true)
            ->assertJsonPath('applied_migrations', $before)->json();
        $this->assertNotContains($file, $data['pending_migrations']);
        $this->assertSame($before, DB::table($migrationTable)->count());
        $this->postJson($path, ['update' => true])->assertStatus(405);
        DB::table('staff_roles')->update(['role_id' => 2]);
        $this->getJson($path)->assertForbidden();
    }
}
