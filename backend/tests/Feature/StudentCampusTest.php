<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class StudentCampusTest extends SchoolTestCase
{
    private array $fields = ['session_id' => 22, 'firstname' => 'Campus student', 'admission_no' => 'CAMP-1', 'class_section_id' => 1];

    private function setupCampus(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->postJson('/api/academics/sessions/22/activate')->assertOk();
        DB::table('classes')->insert([['id' => 1, 'class' => 'Five'], ['id' => 2, 'class' => 'Six']]);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('class_sections')->insert([['id' => 1, 'class_id' => 1, 'section_id' => 1], ['id' => 2, 'class_id' => 2, 'section_id' => 1]]);
        DB::table('transport_route')->insert([
            ['id' => 1, 'route_title' => 'Route A'], ['id' => 2, 'route_title' => 'Route B'],
        ]);
        DB::table('vehicles')->insert([
            ['id' => 1, 'vehicle_no' => 'TEST-A', 'max_seating_capacity' => '1'],
            ['id' => 2, 'vehicle_no' => 'TEST-B', 'max_seating_capacity' => '2'],
        ]);
        DB::table('vehicle_routes')->insert([
            ['id' => 1, 'route_id' => 1, 'vehicle_id' => 1],
            ['id' => 2, 'route_id' => 2, 'vehicle_id' => 2],
            ['id' => 3, 'route_id' => 1, 'vehicle_id' => 2],
        ]);
        DB::table('pickup_point')->insert([
            ['id' => 1, 'name' => 'Pickup A'], ['id' => 2, 'name' => 'Pickup B'],
        ]);
        DB::table('route_pickup_point')->insert([
            ['id' => 1, 'session_id' => 22, 'transport_route_id' => 1, 'pickup_point_id' => 1, 'fees' => '100.00', 'order_number' => 1],
            ['id' => 2, 'session_id' => 22, 'transport_route_id' => 2, 'pickup_point_id' => 2, 'fees' => '150.00', 'order_number' => 1],
            ['id' => 3, 'session_id' => 99, 'transport_route_id' => 1, 'pickup_point_id' => 1, 'fees' => '200.00', 'order_number' => 1],
        ]);
        DB::table('transport_feemaster')->insert([
            ['id' => 1, 'session_id' => 22, 'month' => 'April', 'due_date' => '2026-04-10'],
            ['id' => 2, 'session_id' => 22, 'month' => 'May', 'due_date' => '2026-05-10'],
            ['id' => 3, 'session_id' => 99, 'month' => 'June', 'due_date' => '2026-06-10'],
        ]);
        DB::table('hostel')->insert([['id' => 1, 'hostel_name' => 'Sample hostel', 'intake' => 1], ['id' => 2, 'hostel_name' => 'Another hostel', 'intake' => 3]]);
        DB::table('room_types')->insert(['id' => 1, 'room_type' => 'Single']);
        DB::table('hostel_rooms')->insert([
            ['id' => 1, 'hostel_id' => 1, 'room_type_id' => 1, 'room_no' => '101', 'no_of_bed' => 1, 'cost_per_bed' => '300.00'],
            ['id' => 2, 'hostel_id' => 1, 'room_type_id' => 1, 'room_no' => '102', 'no_of_bed' => 2, 'cost_per_bed' => '400.00'],
            ['id' => 3, 'hostel_id' => 2, 'room_type_id' => 1, 'room_no' => '201', 'no_of_bed' => 2, 'cost_per_bed' => '500.00'],
        ]);
    }

    private function values(array $overrides = []): array
    {
        return ['session_id' => 22, 'campus' => $overrides + [
            'enabled' => true, 'vehicle_route_id' => 1, 'pickup_id' => 1, 'hostel_room_id' => 1, 'month_ids' => [1, 2],
        ]];
    }

    private function student(string $admission): array
    {
        $id = $this->postJson('/api/students', ['admission_no' => $admission] + $this->fields)->assertCreated()->json('id');
        return [$id, DB::table('student_session')->where('student_id', $id)->value('id')];
    }

    public function test_campus_assignment_is_scoped_capacity_checked_and_payment_safe(): void
    {
        $this->getJson('/api/student-campus/options')->assertUnauthorized();
        $this->setupCampus();
        $this->getJson('/api/student-campus/options')->assertOk()->assertJsonCount(2, 'months')->assertJsonCount(2, 'pickups');
        [$student, $enrollment] = $this->student('CAMP-1');
        [$other, $otherEnrollment] = $this->student('CAMP-2');
        $url = '/api/students/'.$student.'/campus/'.$enrollment;
        $otherUrl = '/api/students/'.$other.'/campus/'.$otherEnrollment;

        $this->getJson($url)->assertOk()->assertJsonPath('current.vehicle_route_id', null)->assertJsonCount(0, 'charges');
        $this->getJson('/api/students/'.$other.'/campus/'.$enrollment)->assertNotFound();
        $this->patchJson($url, ['session_id' => 99] + $this->values())->assertConflict();
        $this->patchJson($url, $this->values(['pickup_id' => 2]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['pickup_id' => 3]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['month_ids' => [3]]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['month_ids' => [1,1]]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['pickup_id' => null]))->assertUnprocessable();
        $this->assertDatabaseCount('student_transport_fees', 0);

        $this->patchJson($url, $this->values())->assertOk();
        $this->assertDatabaseHas('student_session', ['id' => $enrollment, 'vehroute_id' => 1, 'route_pickup_point_id' => 1, 'hostel_room_id' => 1]);
        $this->assertDatabaseHas('students', ['id' => $student, 'hostel_room_id' => 1]);
        $this->assertDatabaseCount('student_transport_fees', 2);
        $this->assertDatabaseCount('student_fees_deposite', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('current.month_ids', [1,2])->assertJsonPath('current.hostel_room_id', 1)->assertJsonCount(2, 'charges');
        $this->patchJson($url, $this->values())->assertOk();
        $this->assertDatabaseCount('student_transport_fees', 2);

        // Another class of the same student must not count as a new seat/bed
        // or receive duplicate transport fee months.
        $additional = DB::table('student_session')->insertGetId(['student_id' => $student, 'session_id' => 22, 'class_id' => 2, 'section_id' => 1, 'is_leave' => 0]);
        $this->patchJson('/api/students/'.$student.'/campus/'.$additional, $this->values())->assertUnprocessable();
        $this->patchJson($otherUrl, $this->values(['hostel_room_id' => null]))->assertUnprocessable();
        $this->patchJson($otherUrl, $this->values(['vehicle_route_id' => null, 'pickup_id' => null, 'month_ids' => []]))->assertUnprocessable();
        $this->patchJson($otherUrl, $this->values(['vehicle_route_id' => null, 'pickup_id' => null, 'month_ids' => [], 'hostel_room_id' => 2]))->assertUnprocessable();

        $firstCharge = DB::table('student_transport_fees')->where('student_session_id', $enrollment)->where('transport_feemaster_id', 1)->value('id');
        DB::table('student_fees_deposite')->insert(['student_transport_fee_id' => $firstCharge, 'amount_detail' => '{"1":{"amount":"10.00"}}']);
        $this->getJson($url)->assertJsonPath('charges.0.protected', true);
        $this->patchJson($url, $this->values(['month_ids' => [2]]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['vehicle_route_id' => 2, 'pickup_id' => 2]))->assertUnprocessable();
        $this->patchJson($url, $this->values(['month_ids' => [1], 'hostel_room_id' => null]))->assertOk();
        $this->assertDatabaseHas('student_transport_fees', ['id' => $firstCharge]);
        $this->assertDatabaseCount('student_transport_fees', 1);
        $this->assertDatabaseHas('student_session', ['id' => $enrollment, 'hostel_room_id' => null]);
        $this->assertDatabaseHas('student_session', ['id' => $additional, 'hostel_room_id' => null]);
        $this->assertDatabaseHas('students', ['id' => $student, 'hostel_room_id' => 0]);
        $this->assertDatabaseCount('student_fees_deposite', 1);

        // Unassigned bed can be booked by another student, and not by a
        // portal user or a staff role without the relevant permissions.
        $this->patchJson($otherUrl, $this->values(['vehicle_route_id' => null, 'pickup_id' => null, 'month_ids' => []]))->assertOk();
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson($url)->assertForbidden();
        $this->patchJson($url, $this->values())->assertForbidden();
    }

    public function test_online_admission_requires_review_and_copies_campus_assignment(): void
    {
        $this->setupCampus();
        $application = DB::table('online_admissions')->insertGetId([
            'reference_no' => 'CAMP-APP', 'firstname' => 'Online student', 'dob' => '2016-04-01', 'gender' => 'Female',
            'class_section_id' => 1, 'form_status' => 1, 'is_enroll' => 0,
            'route_id' => 1, 'vehroute_id' => 1, 'hostel_room_id' => 1,
        ]);
        $url = '/api/student-information/online-admissions/'.$application.'/enroll';
        $data = ['session_id' => 22, 'class_section_id' => 1, 'admission_no' => 'CAMP-ONLINE'];
        $this->postJson($url, $data)->assertUnprocessable();
        $this->postJson($url, $data + $this->values())->assertUnprocessable();
        $this->postJson($url, $data + ['campus_reviewed' => true] + $this->values(['pickup_id' => 2]))->assertUnprocessable();
        $this->assertDatabaseMissing('students', ['admission_no' => 'CAMP-ONLINE']);
        $this->assertDatabaseCount('student_transport_fees', 0);
        $student = $this->postJson($url, $data + ['campus_reviewed' => true] + $this->values())->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id', $student)->value('id');
        $this->assertDatabaseHas('student_session', ['id' => $enrollment, 'vehroute_id' => 1, 'route_pickup_point_id' => 1, 'hostel_room_id' => 1]);
        $this->assertDatabaseCount('student_transport_fees', 2);
        $this->assertDatabaseHas('online_admissions', ['id' => $application, 'is_enroll' => 1, 'route_id' => 1, 'vehroute_id' => 1, 'hostel_room_id' => 1]);
    }

    public function test_admission_applies_campus_assignment_atomically(): void
    {
        $this->setupCampus();
        $id = $this->postJson('/api/students', $this->fields + $this->values())->assertCreated()->json('id');
        $enrollment = DB::table('student_session')->where('student_id', $id)->value('id');
        $this->assertDatabaseHas('student_session', ['id' => $enrollment, 'vehroute_id' => 1, 'hostel_room_id' => 1]);
        $this->assertDatabaseCount('student_transport_fees', 2);
        $this->postJson('/api/students', ['admission_no' => 'CAMP-INVALID'] + $this->fields + $this->values())->assertUnprocessable();
        $this->assertDatabaseMissing('students', ['admission_no' => 'CAMP-INVALID']);
        $this->assertDatabaseCount('student_transport_fees', 2);
    }
}
