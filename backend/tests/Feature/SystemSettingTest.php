<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class SystemSettingTest extends SchoolTestCase
{
    public function test_general_setting_can_initialize_and_update_only_allowed_fields(): void
    {
        $this->admin();
        $path = '/api/system-settings/general';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($path)->assertOk()
            ->assertJsonPath('configured', false)
            ->assertJsonPath('can_edit', true)->json();
        $this->assertDatabaseCount('sch_settings', 0);
        $session = $initial['options']['sessions'][0]['value'];
        $currency = $initial['options']['currencies'][0]['value'];
        $payload = [
            'name' => 'QA School',
            'dise_code' => 'QA-2026',
            'address' => 'Sample address',
            'phone' => '0123456789',
            'email' => 'school@example.test',
            'start_month' => '4',
            'date_format' => 'd-m-Y',
            'timezone' => 'Asia/Kolkata',
            'start_week' => 'Monday',
            'currency_format' => '#,##,###.##',
            'currency_place' => 'before_number',
            'session_ref' => $session,
            'currency_ref' => $currency,
            'confirmed' => true,
        ];
        $this->patchJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['session_ref' => '22']))->assertNotFound();
        $this->patchJson($path, array_replace($payload, ['currency_ref' => null]))->assertUnprocessable();
        $this->assertDatabaseCount('sch_settings', 0);
        $this->patchJson($path, $payload)->assertOk();
        $this->assertDatabaseCount('sch_settings', 1);
        $school = DB::table('sch_settings')->first();
        $this->assertSame('QA School', $school->name);
        $this->assertSame('Asia/Kolkata', $school->timezone);
        $this->assertSame('yes', DB::table('academic_sessions')->where('id', $school->session_id)->value('is_active'));
        $this->assertNotEmpty($school->cron_secret_key);
        $read = $this->getJson($path)->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('values.name', 'QA School')
            ->assertJsonPath('values.session_ref', $session)
            ->assertJsonMissingPath('values.cron_secret_key')
            ->assertJsonMissingPath('values.id')
            ->assertJsonMissingPath('values.folder_path')->json();
        $this->patchJson($path, array_replace($payload, ['name' => 'Updated school', 'timezone' => 'bad-zone']))->assertUnprocessable();
        $this->patchJson($path, array_replace($payload, ['name' => 'Updated school', 'session_ref' => $read['options']['sessions'][1]['value'], 'cron_secret_key' => 'bad', 'folder_path' => 'bad']))->assertOk();
        $updated = DB::table('sch_settings')->first();
        $this->assertSame('Updated school', $updated->name);
        $this->assertSame($school->cron_secret_key, $updated->cron_secret_key);
        $this->assertSame($school->folder_path, $updated->folder_path);
        $this->assertNotSame($school->session_id, $updated->session_id);
        $this->assertSame(1, DB::table('academic_sessions')->where('is_active', 'yes')->count());
        $this->getJson('/api/academics/workspace/sessions')->assertOk();
        $this->assertDatabaseCount('sch_settings', 1);
    }
}
