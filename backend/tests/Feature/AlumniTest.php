<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class AlumniTest extends SchoolTestCase
{
    private function path(string $path, array $params = []): string
    {
        return '/api/alumni/'.$path.($params ? '?'.http_build_query($params) : '');
    }

    public function test_alumni_filters_profiles_events_and_simulation(): void
    {
        Storage::fake('local');
        Mail::fake();
        Http::fake();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();

        DB::table('classes')->insert(['id' => 101, 'class' => 'Final year']);
        DB::table('sections')->insert([['id' => 101, 'section' => 'A'], ['id' => 102, 'section' => 'B']]);
        DB::table('class_sections')->insert([['class_id' => 101, 'section_id' => 101], ['class_id' => 101, 'section_id' => 102]]);
        DB::table('students')->insert([
            ['id' => 101, 'firstname' => 'QA', 'lastname' => 'Graduate', 'admission_no' => 'AL001', 'is_active' => 'yes'],
            ['id' => 102, 'firstname' => 'Current', 'lastname' => 'Student', 'admission_no' => 'AL002', 'is_active' => 'yes'],
            ['id' => 103, 'firstname' => 'Other', 'lastname' => 'Graduate', 'admission_no' => 'AL003', 'is_active' => 'yes'],
        ]);
        DB::table('student_session')->insert([
            ['student_id' => 101, 'class_id' => 101, 'section_id' => 101, 'session_id' => 22, 'is_alumni' => 1],
            ['student_id' => 102, 'class_id' => 101, 'section_id' => 101, 'session_id' => 22, 'is_alumni' => 0],
            ['student_id' => 103, 'class_id' => 101, 'section_id' => 102, 'session_id' => 22, 'is_alumni' => 1],
        ]);
        $initial = $this->getJson($this->path('students'))->assertOk()->assertJsonPath('total', 2)
            ->assertJsonMissingPath('rows.0.id')->json();
        $options = $initial['options'];
        $session = collect($options['sessions'])->firstWhere('name', DB::table('academic_sessions')->where('id', 22)->value('session'))['ref'];
        $class = collect($options['classes'])->firstWhere('name', 'Final year')['ref'];
        $section = collect($options['sections'])->firstWhere(fn ($row) => $row['class_ref'] === $class && $row['name'] === 'A')['ref'];
        $filters = ['session' => $session, 'class' => $class, 'section' => $section];
        $ref = $this->getJson($this->path('students', $filters))->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.name', 'QA Graduate')->json('rows.0.ref');
        $this->getJson($this->path('students', ['q' => 'AL002']))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->path('students', ['q' => 'AL003']))->assertOk()->assertJsonPath('total', 1);

        $profile = ['current_phone' => '9999999999', 'current_email' => 'graduate@example.test', 'occupation' => 'Engineer', 'address' => 'QA address'];
        $this->postJson($this->path('students', ['ref' => $ref]), $profile)->assertUnprocessable();
        $this->postJson($this->path('students', ['ref' => '101']), ['confirmed' => true] + $profile)->assertNotFound();
        $this->postJson($this->path('students', ['ref' => $ref]), ['confirmed' => true, 'current_phone' => ''])->assertUnprocessable();
        $this->post($this->path('students', ['ref' => $ref]), ['confirmed' => '1', 'photo' => UploadedFile::fake()->image('photo.png')] + $profile)->assertOk();
        $this->getJson($this->path('students', $filters))->assertOk()->assertJsonPath('rows.0.registered', true)->assertJsonPath('rows.0.has_photo', true);
        $this->get($this->path('students/photo', ['ref' => $ref]))->assertOk();
        $this->postJson($this->path('students', ['ref' => $ref]), ['confirmed' => true, 'occupation' => 'Teacher'] + $profile)->assertOk();
        $this->assertDatabaseCount('alumni_students', 1);
        $this->get($this->path('students/export/pdf', $filters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($this->path('students/export/xlsx', $filters))->assertOk();

        $event = ['confirmed' => true, 'title' => 'Reunion', 'event_for' => 'class', 'session_ref' => $session, 'class_ref' => $class,
            'sections' => [$section], 'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
            'note' => 'Meet graduates', 'event_notification_message' => 'Join the reunion'];
        $this->postJson($this->path('events'), ['to_date' => '2026-12-01'] + $event)->assertUnprocessable();
        $this->postJson($this->path('events'), ['sections' => []] + $event)->assertUnprocessable();
        $this->postJson($this->path('events'), ['email' => true] + $event)->assertStatus(503);
        config(['communicate.simulation' => true]);
        $eventRef = $this->postJson($this->path('events'), ['email' => true, 'sms' => true, 'template_id' => 'QA'] + $event)->assertOk()->json('ref');
        $this->assertDatabaseCount('messages', 2);
        $metadata = json_decode(DB::table('messages')->where('send_through', 'email')->value('group_list'), true);
        $this->assertSame('simulated', $metadata['state']);
        $this->assertSame(1, $metadata['eligible']);
        $this->assertSame(0, $metadata['accepted']);
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->getJson($this->path('events'))->assertOk()->assertJsonPath('rows.0.title', 'Reunion')->assertJsonPath('rows.0.class_ref', $class)->assertJsonMissingPath('rows.0.id');
        $this->getJson($this->path('events/calendar', ['from' => '2026-12-25', 'to' => '2026-12-31']))->assertOk()->assertJsonCount(1, 'rows');
        $this->postJson($this->path('events', ['ref' => $eventRef]), ['title' => 'Updated reunion'] + $event)->assertOk();
        $this->get($this->path('events/export/xlsx'))->assertOk();
        $this->deleteJson($this->path('events', ['ref' => $eventRef]), ['confirmed' => true])->assertOk();
        $this->deleteJson($this->path('students', ['ref' => $ref]), ['confirmed' => true])->assertOk();
        $this->assertDatabaseHas('students', ['id' => 101]);
        $this->assertDatabaseHas('student_session', ['student_id' => 101, 'is_alumni' => 1]);
        $this->assertDatabaseCount('alumni_students', 0);
    }

    public function test_alumni_permissions_are_enforced(): void
    {
        $this->getJson($this->path('students'))->assertUnauthorized();
        $this->admin();
        DB::table('staff_roles')->update(['role_id' => 1]);
        $this->carry($this->login()->assertOk()->assertJsonPath('role', 'Admin'));
        $permission = DB::table('permission_category')->where('short_code', 'manage_alumni')->value('id');
        DB::table('roles_permissions')->where('role_id', 1)->where('perm_cat_id', $permission)->update(['can_view' => 0]);
        $this->getJson($this->path('students'))->assertForbidden();
        $this->getJson($this->path('students/photo', ['ref' => '1']))->assertForbidden();
        $eventPermission = DB::table('permission_category')->where('short_code', 'events')->value('id');
        DB::table('roles_permissions')->where('role_id', 1)->where('perm_cat_id', $eventPermission)->update(['can_view' => 0]);
        $this->getJson($this->path('events'))->assertForbidden();
        $this->getJson($this->path('events/calendar', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertForbidden();
        $this->postJson($this->path('events'), ['confirmed' => true])->assertForbidden();
    }
}
