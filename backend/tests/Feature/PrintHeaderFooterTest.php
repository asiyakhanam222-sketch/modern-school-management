<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PrintHeaderFooterTest extends SchoolTestCase
{
    public function test_all_six_templates_secure_uploads_and_preview(): void
    {
        Storage::fake('local');
        $this->admin();
        $path = '/api/system-settings/print-header-footer';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $types = ['student_receipt', 'staff_payslip', 'online_admission_receipt', 'online_exam', 'general_purpose', 'email'];
        $this->getJson($path)->assertOk()->assertJsonCount(6, 'templates')->assertJsonPath('type', 'student_receipt');
        $this->getJson($path.'?type=invalid')->assertUnprocessable();
        foreach ($types as $type) {
            $initial = $this->getJson($path.'?type='.$type)->assertOk()->json();
            $payload = ['type' => $type, 'confirmed' => true, 'revision' => $initial['revision'], 'footer' => '<p><strong>QA Footer</strong><script>alert(1)</script></p>'];
            $this->postJson($path, $payload)->assertUnprocessable();
            $this->post($path, $payload + ['header_image' => UploadedFile::fake()->create('bad.png', 1, 'text/plain')], ['Accept' => 'application/json'])->assertUnprocessable();
            $this->post($path, $payload + ['header_image' => UploadedFile::fake()->image('header.png', 223, 30)], ['Accept' => 'application/json'])->assertOk();
            $row = DB::table('print_headerfooter')->where('print_type', $type)->first();
            Storage::disk('local')->assertExists('print-header-footer/'.$type.'/'.$row->header_image);
            $this->assertStringContainsString('<strong>QA Footer</strong>', $row->footer_content);
            $this->assertStringNotContainsString('script', $row->footer_content);
            $this->postJson($path, $payload)->assertConflict();
            $saved = $this->getJson($path.'?type='.$type)->assertOk()->assertJsonPath('has_header', true)->json();
            $this->assertStringStartsWith('data:image/png;base64,', $saved['header']);
            $this->postJson($path, array_replace($payload, ['revision' => $saved['revision'], 'footer' => '<p>Revised</p>']))->assertOk();
            $this->assertDatabaseHas('print_headerfooter', ['print_type' => $type, 'header_image' => $row->header_image, 'footer_content' => '<p>Revised</p>']);
        }
        $this->getJson('/api/print-branding?type=student_receipt')->assertOk()->assertJsonPath('footer', '<p>Revised</p>');
        $this->getJson('/api/print-branding?type=email')->assertUnprocessable();
        $this->assertSame(6, DB::table('print_headerfooter')->count());
        $preview = $this->get($path.'/preview?type=email')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->getJson('/api/system-settings/notifications')->assertOk()->assertJsonPath('email_header_configured', true)->assertJsonPath('email_footer', '<p>Revised</p>');
    }
}
