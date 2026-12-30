<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class CertificateTest extends SchoolTestCase
{
    private function path(string $path, array $query = []): string
    {
        return '/api/certificate/'.$path.($query ? '?'.http_build_query($query) : '');
    }

    private function setupRoster(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        DB::table('students')->insert([
            ['id' => 1, 'firstname' => 'QA', 'lastname' => 'Student', 'admission_no' => 'QA1', 'is_active' => 'yes', 'father_name' => 'Parent', 'dob' => '2014-01-01'],
            ['id' => 2, 'firstname' => 'Other', 'lastname' => 'Student', 'admission_no' => 'QA2', 'is_active' => 'yes', 'father_name' => 'Other parent', 'dob' => '2013-01-01'],
        ]);
        DB::table('student_session')->insert([
            ['id' => 1, 'student_id' => 1, 'class_id' => 1, 'section_id' => 1, 'session_id' => 22, 'is_leave' => 0],
            ['id' => 2, 'student_id' => 2, 'class_id' => 1, 'section_id' => 1, 'session_id' => 22, 'is_leave' => 0],
        ]);
    }

    public function test_all_template_crud_generation_and_private_uploads(): void
    {
        Storage::fake('local');
        $this->setupRoster();
        foreach (['student-certificate', 'student-id-card', 'staff-id-card'] as $kind) {
            $path = 'templates/'.$kind;
            $name = $kind === 'student-certificate' ? 'certificate_name' : 'title';
            $input = $kind === 'student-certificate' ? [
                'certificate_name' => 'QA Certificate', 'certificate_text' => 'This certifies [name], class [class], admission [admission_no].',
                'center_header' => 'Achievement', 'content_width' => 850, 'header_height' => 30, 'content_height' => 150, 'footer_height' => 530, 'enable_student_image' => 1,
            ] : [
                'title' => 'QA Card', 'school_name' => 'QA School', 'school_address' => 'Test address', 'header_color' => '#263B53', 'enable_vertical_card' => 1,
                $kind === 'student-id-card' ? 'enable_student_name' : 'enable_name' => 1,
                $kind === 'student-id-card' ? 'enable_student_barcode' : 'enable_staff_barcode' => 1,
            ];
            $this->getJson($this->path($path))->assertOk()->assertJsonPath('total', 0);
            $this->postJson($this->path($path), $input)->assertUnprocessable();
            $imageField = $kind === 'student-certificate' ? 'background_image' : 'background';
            $image = UploadedFile::fake()->image('background.png', 80, 60);
            $ref = $this->post($this->path($path), $input + ['confirmed' => '1', $imageField => $image], ['Accept' => 'application/json'])->assertOk()->json('ref');
            $row = $this->getJson($this->path($path))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.images.'.$imageField, true)->assertJsonMissingPath('rows.0.id')->json('rows.0');
            $this->assertSame($ref, $row['ref']);
            $this->get($this->path($path.'/preview', ['ref' => $ref]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get($this->path($path.'/preview', ['ref' => '1']))->assertNotFound();
            $this->postJson($this->path($path, ['ref' => $ref]), ['confirmed' => true, $name => 'Updated'] + $input)->assertOk();
            $this->getJson($this->path($path, ['q' => 'Updated']))->assertOk()->assertJsonPath('rows.0.'.$name, 'Updated');
            $options = $this->getJson($this->path($path.'/candidates'))->assertOk()->json('options');
            $filters = ['template' => $ref];
            if ($kind !== 'staff-id-card') {
                $filters += ['class' => $options['classes'][0]['ref'], 'pair' => $options['sections'][0]['ref']];
            }
            $response = $this->getJson($this->path($path.'/candidates', $filters))->assertOk();
            $this->assertGreaterThanOrEqual(1, $response->json('total'));
            $refs = array_column($response->json('rows'), 'ref');
            $this->postJson($this->path($path.'/generate'), ['template' => $ref, 'refs' => ['1']])->assertNotFound();
            $this->postJson($this->path($path.'/generate'), ['template' => $ref, 'refs' => $refs])->assertOk()->assertHeader('Content-Type', 'application/pdf');
            if ($kind !== 'student-certificate') {
                DB::table('sch_settings')->update(['scan_code_type' => 'qrcode']);
                $this->get($this->path($path.'/preview', ['ref' => $ref]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
                $this->postJson($this->path($path.'/generate'), ['template' => $ref, 'refs' => $refs])->assertOk()->assertHeader('Content-Type', 'application/pdf');
                DB::table('sch_settings')->update(['scan_code_type' => 'barcode']);
            }
            $this->deleteJson($this->path($path, ['ref' => $ref]), ['confirmed' => true])->assertOk();
            $this->getJson($this->path($path))->assertOk()->assertJsonPath('total', 0);
        }
        $this->assertCount(0, Storage::disk('local')->allFiles('certificate-documents'));
    }

    public function test_transfer_fields_custom_data_numbers_reissue_and_verification(): void
    {
        $this->setupRoster();
        // Test schema derives original installer metadata; production migration contains this corrected column.
        if (! Schema::hasColumn('transfer_certificate_settings', 'affiliation_no')) {
            Schema::table('transfer_certificate_settings', fn (Blueprint $table) => $table->string('affiliation_no')->nullable());
        }
        DB::table('custom_fields')->insert(['id' => 1, 'name' => 'Reason for leaving', 'belong_to' => 'transfer_certificate', 'type' => 'input', 'validation' => 1, 'is_active' => 1, 'weight' => 1]);
        $this->getJson($this->path('transfer/access'))->assertOk()->assertJsonCount(4, 'tabs');
        $settings = $this->getJson($this->path('transfer/settings'))->assertOk()->assertJsonPath('next_number', 1)->json();
        $this->postJson($this->path('transfer/settings'), ['confirmed' => true, 'next_number' => 100, 'affiliation_no' => 'AFF1', 'footer_content' => 'Principal signature required'])->assertOk();
        $this->assertDatabaseHas('transfer_certificate_settings', ['tc_no_start' => 100, 'affiliation_no' => 'AFF1']);
        $fields = array_map(fn ($field) => ['key' => $field['key'], 'enabled' => true], $settings['fields']);
        $this->postJson($this->path('transfer/fields'), ['confirmed' => true, 'fields' => $fields])->assertOk();
        $options = $this->getJson($this->path('transfer/students'))->assertOk()->json('options');
        $filters = ['class' => $options['classes'][0]['ref'], 'pair' => $options['sections'][0]['ref']];
        $student = $this->getJson($this->path('transfer/students', $filters + ['mode' => 'prepare', 'q' => 'QA1']))->assertOk()->assertJsonPath('total', 1)->json('rows.0.ref');
        $custom = $this->getJson($this->path('transfer/prepare', ['ref' => $student]))->assertOk()->assertJsonPath('student.name', 'QA Student')->json('fields.0.ref');
        $this->postJson($this->path('transfer/prepare', ['ref' => $student]), ['confirmed' => true, 'values' => []])->assertUnprocessable();
        $this->postJson($this->path('transfer/prepare', ['ref' => $student]), ['confirmed' => true, 'values' => [$custom => 'Relocation']])->assertOk();
        $this->assertDatabaseHas('custom_field_values', ['custom_field_id' => 1, 'belong_table_id' => 1, 'field_value' => 'Relocation']);
        $this->postJson($this->path('transfer/issue'), ['refs' => [$student]])->assertUnprocessable();
        $this->postJson($this->path('transfer/issue'), ['confirmed' => true, 'refs' => [$student]])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseHas('transfer_certificate_no', ['student_session_id' => 1, 'tc_no' => 100, 'is_regenerte' => 0]);
        $this->postJson($this->path('transfer/issue'), ['confirmed' => true, 'refs' => [$student]])->assertOk();
        $this->assertSame(1, DB::table('transfer_certificate_no')->count());
        $this->postJson($this->path('transfer/issue'), ['confirmed' => true, 'refs' => [$student], 'reissue' => true])->assertOk();
        $this->assertDatabaseHas('transfer_certificate_no', ['student_session_id' => 1, 'tc_no' => 101, 'is_regenerte' => 1]);
        $this->get($this->path('transfer/verify', ['number' => 100]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($this->path('transfer/verify', ['number' => 999]))->assertNotFound();
        $this->postJson($this->path('transfer/settings'), ['confirmed' => true, 'next_number' => 100])->assertUnprocessable();
        $this->getJson($this->path('transfer/settings'))->assertOk()->assertJsonPath('next_number', 102);
    }

    public function test_portal_user_cannot_use_certificate_actions(): void
    {
        $this->setupRoster();
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['name' => 'QA School', 'session_id' => 22, 'student_panel_login' => 1]);
        DB::table('portal_users')->insert(['id' => 3, 'user_id' => 1, 'username' => 'student', 'role' => 'student', 'is_active' => 'yes']);
        $user = new User;
        $user->portal_user_id = 3;
        $user->email = 'student@example.test';
        $user->password = Hash::make($this->secret);
        $user->name = 'student';
        $user->save();
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login('student', 'student')->assertOk());
        foreach (['student-certificate', 'student-id-card', 'staff-id-card'] as $kind) {
            $path = 'templates/'.$kind;
            $this->getJson($this->path($path))->assertForbidden();
            $this->getJson($this->path($path.'/candidates'))->assertForbidden();
            $this->postJson($this->path($path), [])->assertForbidden();
            $this->postJson($this->path($path.'/generate'), [])->assertForbidden();
            $this->deleteJson($this->path($path), [])->assertForbidden();
        }
        foreach (['access', 'settings', 'students', 'prepare', 'verify'] as $route) {
            $this->getJson($this->path('transfer/'.$route))->assertForbidden();
        }
        foreach (['settings', 'fields', 'prepare', 'issue'] as $route) {
            $this->postJson($this->path('transfer/'.$route), [])->assertForbidden();
        }
    }
}
