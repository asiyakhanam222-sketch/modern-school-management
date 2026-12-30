<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FileTypeSettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/file-types';

    public function test_settings_limit_real_uploads_without_changing_existing_files(): void
    {
        Storage::fake('local');
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('configured', false);
        $data = [
            'file_extension' => 'PDF, txt', 'file_mime' => 'application/pdf, text/plain', 'file_size' => 100000,
            'image_extension' => 'jpeg', 'image_mime' => 'image/jpeg', 'image_size' => 120000,
            'confirmed' => true,
        ];
        $this->patchJson(self::PATH, array_replace($data, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson(self::PATH, array_replace($data, ['file_extension' => 'php']))->assertUnprocessable();
        $this->patchJson(self::PATH, array_replace($data, ['file_size' => -1]))->assertUnprocessable();
        $this->patchJson(self::PATH, array_replace($data, ['image_mime' => 'text/plain']))->assertUnprocessable();
        $this->patchJson(self::PATH, $data)->assertOk();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('configured', true)->assertJsonPath('settings.file_extension', 'pdf, txt');
        $print = '/api/system-settings/print-header-footer';
        $initial = $this->getJson($print)->assertOk()->assertJsonPath('limits.extensions', ['jpeg'])->assertJsonPath('limits.max_bytes', 120000)->json();
        $body = ['type' => 'student_receipt', 'confirmed' => true, 'revision' => $initial['revision'], 'footer' => '<p>QA</p>'];
        $this->post($print, $body + ['header_image' => UploadedFile::fake()->image('disallowed.png', 223, 30)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($print, $body + ['header_image' => UploadedFile::fake()->image('allowed.jpeg', 223, 30)], ['Accept' => 'application/json'])->assertOk();
        $old = DB::table('print_headerfooter')->where('print_type', 'student_receipt')->value('header_image');
        $this->patchJson(self::PATH, array_replace($data, ['image_extension' => 'png', 'image_mime' => 'image/png']))->assertOk();
        $this->assertSame(1, DB::table('filetypes')->count());
        $this->assertDatabaseHas('print_headerfooter', ['header_image' => $old]);
        Storage::disk('local')->assertExists('print-header-footer/student_receipt/'.$old);
        $this->getJson($print)->assertOk()->assertJsonPath('limits.extensions', ['png']);
        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->patchJson(self::PATH, $data)->assertForbidden();
    }
}
