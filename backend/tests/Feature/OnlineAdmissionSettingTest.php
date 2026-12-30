<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OnlineAdmissionSettingTest extends SchoolTestCase
{
    public function test_legacy_admission_configuration_is_persisted_and_protected(): void
    {
        Storage::fake('local');
        $path = '/api/system-settings/online-admission';
        $this->admin();
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        DB::table('sch_settings')->updateOrInsert(['id' => 1], [
            'online_admission' => 1, 'online_admission_payment' => 'yes',
            'online_admission_amount' => 250, 'guardian_name' => 1,
            'guardian_phone' => 1, 'guardian_pic' => 1, 'religion' => 0,
        ]);
        DB::table('custom_fields')->insert(['belong_to' => 'students', 'name' => 'Emergency details', 'type' => 'input']);
        $this->getJson($path)->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('payment_required', true)->assertJsonPath('amount', 250)
            ->assertJsonCount(41, 'fields')->assertJsonPath('public_connected', true);
        $this->patchJson($path.'/field', ['code' => 'religion', 'enabled' => true, 'confirmed' => true])->assertUnprocessable();
        $this->patchJson($path.'/field', ['code' => 'if_guardian_is', 'enabled' => true])->assertUnprocessable();
        $this->patchJson($path.'/field', ['code' => 'if_guardian_is', 'enabled' => true, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('online_admission_fields', ['name' => 'guardian_photo', 'status' => 1]);
        $this->patchJson($path.'/field', ['code' => 'if_guardian_is', 'enabled' => false, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('online_admission_fields', ['name' => 'guardian_photo', 'status' => 0]);
        $custom = DB::table('custom_fields')->where('name', 'Emergency details')->value('id');
        $this->patchJson($path.'/field', ['code' => 'Emergency details', 'definition_id' => $custom, 'enabled' => true, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('online_admission_fields', ['name' => 'Emergency details', 'status' => 1]);
        $this->postJson($path, ['instruction' => 'Bring certificates', 'conditions' => 'Accept school rules', 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'online_admission_instruction' => 'Bring certificates', 'online_admission_conditions' => 'Accept school rules', 'online_admission_payment' => 'yes']);
        $this->postJson($path, ['form' => UploadedFile::fake()->create('bad.exe', 1), 'confirmed' => true])->assertUnprocessable();
        $this->post($path, ['form' => UploadedFile::fake()->create('form.pdf', 1, 'application/pdf'), 'instruction' => 'Bring certificates', 'conditions' => 'Accept school rules', 'confirmed' => true], ['Accept' => 'application/json'])->assertOk();
        $stored = DB::table('sch_settings')->where('id', 1)->value('online_admission_application_form');
        Storage::disk('local')->assertExists($stored);
        $this->get($path.'/form')->assertOk();
        $this->postJson($path, ['enabled' => true, 'confirmed' => true])->assertUnprocessable();
        DB::table('sch_settings')->where('id', 1)->update(['online_admission_payment' => 'no']);
        $this->postJson($path, ['enabled' => false, 'confirmed' => true])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('enabled', false);
        $this->postJson($path, ['enabled' => true, 'confirmed' => true])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('enabled', true);
        $this->assertDatabaseCount('online_admissions', 0);
    }
}
