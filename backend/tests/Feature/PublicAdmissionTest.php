<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PublicAdmissionTest extends SchoolTestCase
{
    public function test_public_admission_drafts_lookup_and_submission_are_scoped(): void
    {
        Storage::fake('local');
        $this->admin();
        $path = '/api/public-admission';
        DB::table('sch_settings')->updateOrInsert(['id' => 1], [
            'online_admission' => 1, 'online_admission_payment' => 'no',
            'student_email' => 1, 'religion' => 0, 'student_photo' => 1,
            'online_admission_conditions' => 'Accept rules',
        ]);
        DB::table('captcha')->where('name', 'admission')->update(['status' => 0]);
        DB::table('classes')->insert(['id' => 1, 'class' => 'Five']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert(['id' => 1, 'class_id' => 1, 'section_id' => 1]);
        foreach (['student_email', 'student_photo', 'religion'] as $field) {
            DB::table('online_admission_fields')->updateOrInsert(['name' => $field], ['status' => 1]);
        }
        $custom = DB::table('custom_fields')->insertGetId(['belong_to' => 'students', 'name' => 'Emergency contact', 'type' => 'input', 'validation' => 1]);
        DB::table('online_admission_fields')->updateOrInsert(['name' => 'Emergency contact'], ['status' => 1]);
        $this->getJson($path)->assertOk()->assertJsonPath('open', true)->assertJsonCount(2, 'fields')->assertJsonCount(1, 'custom_fields');
        $this->getJson($path.'/review')->assertNotFound();
        $payload = ['firstname' => 'Public applicant', 'dob' => '2015-01-01', 'gender' => 'Female', 'class_section_id' => 1, 'email' => 'student@example.test'];
        $this->postJson($path.'/draft', $payload)->assertUnprocessable();
        $payload['custom_fields'] = [$custom => 'Emergency'];
        $result = $this->post($path.'/draft', $payload + ['religion' => 'Ignored', 'paid_status' => 1, 'image' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json'])->assertOk();
        $reference = $result->json('reference');
        $this->assertMatchesRegularExpression('/^APP-[A-F0-9]{32}$/', $reference);
        $row = DB::table('online_admissions')->where('reference_no', $reference)->first();
        $this->assertSame(0, (int) $row->paid_status);
        $this->assertSame(0, (int) $row->form_status);
        $this->assertEmpty($row->religion);
        Storage::disk('local')->assertExists($row->image);
        $this->assertDatabaseHas('online_admission_custom_field_value', ['belong_table_id' => $row->id, 'custom_field_id' => $custom, 'field_value' => 'Emergency']);
        $this->postJson($path.'/lookup', ['reference' => $reference, 'dob' => '2016-01-01'])->assertNotFound();
        $this->postJson($path.'/lookup', ['reference' => $reference, 'dob' => '2015-01-01'])->assertOk()->assertJsonPath('submitted', false)->assertJsonMissingPath('id');
        $payload['firstname'] = 'Updated applicant';
        $this->postJson($path.'/draft', $payload + ['edit' => true])->assertOk()->assertJsonPath('reference', $reference);
        $this->assertDatabaseCount('online_admissions', 1);
        $this->postJson($path.'/submit', ['accepted' => false])->assertUnprocessable();
        $this->postJson($path.'/submit', ['accepted' => true])->assertOk();
        $this->getJson($path.'/review')->assertOk()->assertJsonPath('submitted', true)->assertJsonPath('values.firstname', 'Updated applicant');
        $this->postJson($path.'/draft', $payload + ['edit' => true])->assertConflict();
        DB::table('sch_settings')->where('id', 1)->update(['online_admission_payment' => 'yes']);
        $this->getJson($path)->assertOk()->assertJsonPath('open', false);
        $this->postJson($path.'/draft', $payload)->assertServiceUnavailable();
        $this->assertDatabaseCount('online_admissions', 1);
    }

    public function test_public_admission_captcha_cannot_be_bypassed(): void
    {
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['online_admission' => 1, 'online_admission_payment' => 'no']);
        DB::table('captcha')->updateOrInsert(['name' => 'admission'], ['status' => 1]);
        $path = '/api/public-admission';
        if (extension_loaded('gd')) {
            $this->getJson($path)->assertOk();
        } else {
            $this->getJson($path)->assertServiceUnavailable();
        }
        $this->postJson($path.'/draft', ['captcha' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $this->assertDatabaseCount('online_admissions', 0);
    }
}
