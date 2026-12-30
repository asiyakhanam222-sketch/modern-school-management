<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class DetailedReportTest extends SchoolTestCase
{
    private function path(string $kind, array $filters = []): string
    {
        return '/api/reports/detail/'.$kind.($filters ? '?'.http_build_query($filters) : '');
    }

    public function test_reports_use_real_enrollments_filters_and_exports(): void
    {
        $this->getJson($this->path('alumni'))->assertUnauthorized();
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();

        DB::table('classes')->insert(['id' => 11, 'class' => 'Report Class']);
        DB::table('sections')->insert(['id' => 11, 'section' => 'Report Section']);
        DB::table('class_sections')->insert(['class_id' => 11, 'section_id' => 11]);
        DB::table('transport_route')->insert(['id' => 11, 'route_title' => 'North route']);
        DB::table('pickup_point')->insert(['id' => 11, 'name' => 'North gate']);
        DB::table('route_pickup_point')->insert(['id' => 11, 'session_id' => 22, 'transport_route_id' => 11, 'pickup_point_id' => 11, 'fees' => '100.00']);
        DB::table('vehicles')->insert(['id' => 11, 'vehicle_no' => 'QA Bus', 'driver_name' => 'QA Driver']);
        DB::table('vehicle_routes')->insert(['id' => 11, 'route_id' => 11, 'vehicle_id' => 11]);
        DB::table('hostel')->insert(['id' => 11, 'hostel_name' => 'QA Hostel']);
        DB::table('room_types')->insert(['id' => 11, 'room_type' => 'Shared']);
        DB::table('hostel_rooms')->insert(['id' => 11, 'hostel_id' => 11, 'room_type_id' => 11, 'room_no' => '101', 'cost_per_bed' => '250.00']);
        DB::table('students')->insert([
            ['id' => 11, 'firstname' => 'Current', 'lastname' => 'Student', 'is_active' => 'yes', 'admission_no' => 'QA001'],
            ['id' => 12, 'firstname' => 'Former', 'lastname' => 'Student', 'is_active' => 'yes', 'admission_no' => 'QA002'],
        ]);
        DB::table('student_session')->insert([
            ['student_id' => 11, 'session_id' => 22, 'class_id' => 11, 'section_id' => 11, 'is_leave' => 0, 'is_alumni' => 0, 'hostel_room_id' => 11, 'vehroute_id' => 11, 'route_pickup_point_id' => 11],
            ['student_id' => 12, 'session_id' => 22, 'class_id' => 11, 'section_id' => 11, 'is_leave' => 0, 'is_alumni' => 1, 'hostel_room_id' => null, 'vehroute_id' => null, 'route_pickup_point_id' => null],
        ]);
        DB::table('alumni_students')->insert(['student_id' => 12, 'current_email' => 'qa@example.test', 'current_phone' => '123', 'occupation' => 'Engineer', 'address' => 'Test']);
        $transport = $this->getJson($this->path('transport'))->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('rows.0.Route title', 'North route')->assertJsonPath('rows.0.Vehicle number', 'QA Bus')->json();
        $route = collect($transport['options']['route'])->firstWhere('name', 'North route')['ref'];
        $this->getJson($this->path('transport', ['route' => $route]))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->path('transport', ['route' => '11']))->assertNotFound();
        $this->getJson($this->path('transport', ['q' => 'QA002']))->assertOk()->assertJsonPath('total', 0);
        $hostel = $this->getJson($this->path('hostel'))->assertOk()->assertJsonPath('rows.0.Room number/name', '101')->json();
        $class = collect($hostel['options']['class'])->firstWhere('name', 'Report Class')['ref'];
        $section = collect($hostel['options']['section'])->firstWhere('name', 'Report Section')['ref'];
        $this->getJson($this->path('hostel', compact('class', 'section')))->assertOk()->assertJsonPath('total', 1);
        $alumni = $this->getJson($this->path('alumni'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.Occupation', 'Engineer')->json();
        $session = collect($alumni['options']['session'])->firstWhere('name', DB::table('academic_sessions')->where('id', 22)->value('session'))['ref'];
        $this->getJson($this->path('alumni', compact('session', 'class', 'section')))->assertOk()->assertJsonPath('rows.0.Student name', 'Former Student');
        foreach (['transport', 'hostel', 'alumni'] as $kind) {
            $this->get($this->path($kind.'/export/pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get($this->path($kind.'/export/xlsx'))->assertOk();
        }
        DB::table('logs')->insert(['message' => 'QA test event', 'action' => 'create', 'time' => '2026-12-24 12:00:00']);
        $this->getJson($this->path('audit-trail', ['q' => 'QA test event', 'action' => 'create']))->assertOk()->assertJsonPath('total', 1);
        $this->getJson($this->path('audit-trail', ['from' => '2026-12-25']))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->path('user-log'))->assertOk()->assertJsonMissingPath('rows.0.id');
        $this->getJson($this->path('user-log', ['q' => 'QA']))->assertOk()->assertJsonPath('rows.0.User', 'QA');
        $this->get($this->path('user-log/export/xlsx'))->assertOk();
        $this->get($this->path('audit-trail/export/pdf', ['q' => 'QA test event']))->assertOk();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0]);
        foreach (['transport', 'hostel', 'alumni', 'user-log', 'audit-trail'] as $kind) {
            $this->getJson($this->path($kind))->assertForbidden();
            $this->getJson($this->path($kind.'/export/pdf'))->assertForbidden();
        }
        $this->assertDatabaseCount('students', 2);
    }
}
