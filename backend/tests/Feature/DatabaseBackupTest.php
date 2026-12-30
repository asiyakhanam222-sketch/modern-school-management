<?php

namespace Tests\Feature;

use App\Services\DatabaseBackup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DatabaseBackupTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/backup';

    public function test_private_backup_upload_verification_download_and_archive(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'backups')->assertJsonPath('can_create', false);
        $this->postJson(self::PATH, ['confirmed' => false])->assertUnprocessable();
        $this->postJson(self::PATH, ['confirmed' => true])->assertStatus(503);
        $this->post(self::PATH.'/upload', ['confirmed' => '1', 'file' => UploadedFile::fake()->create('not-sql.php', 1)], ['Accept' => 'application/json'])->assertUnprocessable();

        $sql = "CREATE TABLE example (id INT);\nINSERT INTO example VALUES (4);\n";
        $this->post(self::PATH.'/upload', ['confirmed' => '1', 'file' => UploadedFile::fake()->createWithContent('legacy.sql', $sql)], ['Accept' => 'application/json'])->assertOk();
        $items = $this->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'backups')->json('backups');
        $name = $items[0]['name'];
        $this->assertStringStartsWith('upload-', $name);
        $this->assertSame($sql, Storage::disk('local')->get('database-backups/'.$name));
        $this->getJson(self::PATH.'/verify?name='.$name)->assertOk()->assertJsonPath('trusted', false)->assertJsonPath('command', null);
        $this->get(self::PATH.'/download?name='.$name)->assertOk()->assertDownload($name);
        $this->getJson(self::PATH.'/download?name=../.env')->assertNotFound();
        $this->deleteJson(self::PATH, ['name' => $name, 'confirmed' => false])->assertUnprocessable();
        $this->deleteJson(self::PATH, ['name' => $name, 'confirmed' => true])->assertOk();
        Storage::disk('local')->assertMissing('database-backups/'.$name);
        Storage::disk('local')->assertExists('database-backups/deleted/'.$name);
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'backups');
        $this->assertSame(0, DB::table('sch_settings')->count());
    }

    public function test_trusted_backup_is_verified_and_live_restore_target_is_refused(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->carry($this->login()->assertOk());
        $payload = "CREATE TABLE example (id INT);\n";
        $key = hash_hmac('sha256', 'school-database-backup-v1', (string) config('app.key'), true);
        $signature = hash_hmac('sha256', $payload, $key);
        $signed = '-- Smart School signed SQL v1 '.$signature."\n".$payload;
        $this->post(self::PATH.'/upload', ['confirmed' => '1', 'file' => UploadedFile::fake()->createWithContent('signed.sql', $signed)], ['Accept' => 'application/json'])->assertOk();
        $name = $this->getJson(self::PATH)->assertOk()->json('backups.0.name');
        $this->getJson(self::PATH.'/verify?name='.$name)->assertOk()->assertJsonPath('trusted', true);
        try {
            app(DatabaseBackup::class)->restoreIsolated($name, DB::connection()->getDatabaseName());
            $this->fail('Active database must never be used as a restore target');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        Storage::disk('local')->append('database-backups/'.$name, 'tampered');
        $this->getJson(self::PATH.'/verify?name='.$name)->assertOk()->assertJsonPath('trusted', false);
    }

    public function test_cron_key_and_super_admin_boundary(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->getJson(self::PATH.'/cron-key')->assertConflict();
        DB::table('sch_settings')->insert(['id' => 1, 'name' => 'QA School', 'cron_secret_key' => 'test-secret']);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('has_cron_key', true)->assertJsonMissingPath('cron_secret_key');
        $this->getJson(self::PATH.'/cron-key')->assertOk()->assertJsonPath('key', 'test-secret');
        $this->postJson(self::PATH.'/cron-key', ['confirmed' => false])->assertUnprocessable();
        $this->postJson(self::PATH.'/cron-key', ['confirmed' => true])->assertOk();
        $this->assertNotSame('test-secret', DB::table('sch_settings')->value('cron_secret_key'));
        $this->assertSame(64, strlen(DB::table('sch_settings')->value('cron_secret_key')));
        DB::table('staff_roles')->update(['role_id' => 1]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->getJson(self::PATH.'/cron-key')->assertForbidden();
        $this->postJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $this->postJson(self::PATH.'/upload', [])->assertForbidden();
        $this->getJson(self::PATH.'/download?name=x')->assertForbidden();
        $this->getJson(self::PATH.'/verify?name=x')->assertForbidden();
        $this->deleteJson(self::PATH, [])->assertForbidden();
    }
}
