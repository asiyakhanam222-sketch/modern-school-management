<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Academics\AcademicReference;
use App\Services\SchoolAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserStatusTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/users';

    private function fixtures(): array
    {
        $session = DB::table('academic_sessions')->value('id');
        DB::table('sch_settings')->insert(['id' => 1, 'session_id' => $session, 'guardian_name' => 1, 'student_panel_login' => 1, 'parent_panel_login' => 1]);
        DB::table('classes')->insert(['id' => 1, 'class' => 'QA Class']);
        DB::table('sections')->insert(['id' => 1, 'section' => 'A']);
        DB::table('portal_users')->insert([
            ['id' => 11, 'user_id' => 21, 'username' => 'qa-student', 'role' => 'student', 'is_active' => 'yes'],
            ['id' => 12, 'user_id' => 0, 'username' => 'qa-parent', 'role' => 'parent', 'is_active' => 'yes'],
        ]);
        DB::table('students')->insert([
            ['id' => 21, 'parent_id' => 12, 'admission_no' => 'QA-01', 'firstname' => 'Test', 'lastname' => 'Student', 'guardian_name' => 'QA Parent', 'guardian_phone' => '1234567890', 'is_active' => 'yes'],
            ['id' => 22, 'parent_id' => 12, 'admission_no' => 'QA-02', 'firstname' => 'Sibling', 'lastname' => 'Student', 'guardian_name' => 'QA Parent', 'guardian_phone' => '1234567890', 'is_active' => 'yes'],
        ]);
        DB::table('student_session')->insert([
            ['student_id' => 21, 'session_id' => $session, 'class_id' => 1, 'section_id' => 1],
            ['student_id' => 21, 'session_id' => $session, 'class_id' => 1, 'section_id' => 1],
            ['student_id' => 22, 'session_id' => $session, 'class_id' => 1, 'section_id' => 1],
        ]);
        $users = [];
        foreach (['student' => 11, 'parent' => 12] as $role => $id) {
            $user = new User;
            $user->portal_user_id = $id;
            $user->email = $role.'@example.test';
            $user->name = 'QA '.$role;
            $user->password = Hash::make($this->secret);
            $user->save();
            $users[$role] = $user;
        }
        $staff = (array) DB::table('staff')->first();
        unset($staff['id']);
        $staff['employee_id'] = 'QA-STAFF';
        $staff['email'] = 'staff@example.test';
        $staff['name'] = 'QA Staff';
        $staffId = DB::table('staff')->insertGetId($staff);
        DB::table('staff_roles')->insert(['staff_id' => $staffId, 'role_id' => 1, 'is_active' => 1]);
        $user = new User;
        $user->staff_id = $staffId;
        $user->name = 'QA Staff';
        $user->email = 'staff@example.test';
        $user->password = Hash::make($this->secret);
        $user->save();
        $users['staff'] = $user;

        return $users;
    }

    public function test_account_lists_filters_exports_and_status_changes_reach_authentication(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $users = $this->fixtures();
        $access = app(SchoolAccess::class);
        foreach ($users as $group => $user) {
            $this->assertNotNull($access->context($user));
            $row = $this->getJson(self::PATH.'?group='.$group)->assertOk()->assertJsonPath('total', 1)->json('rows.0');
            $this->assertTrue($row['linked']);
            $this->assertTrue($row['active']);
            $this->assertArrayNotHasKey('id', $row);
            $this->assertArrayNotHasKey('password', $row);
            $payload = ['group' => $group, 'account_ref' => $row['ref'], 'active' => false, 'confirmed' => true];
            $this->patchJson(self::PATH, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
            $this->patchJson(self::PATH, $payload)->assertOk();
            $this->assertNull($access->context($user));
            $this->getJson(self::PATH.'?group='.$group.'&status=inactive')->assertOk()->assertJsonPath('total', 1);
            $this->patchJson(self::PATH, array_replace($payload, ['active' => true]))->assertOk();
            $this->assertNotNull($access->context($user));
            $this->getJson(self::PATH.'?group='.$group.'&search=missing-record')->assertOk()->assertJsonPath('total', 0);
        }
        $this->assertDatabaseHas('students', ['id' => 21, 'is_active' => 'yes']);
        $this->assertDatabaseHas('students', ['id' => 22, 'is_active' => 'yes']);
        $response = $this->getJson(self::PATH.'?group=student&search=QA-01')->assertOk()->assertJsonPath('total', 1);
        $this->assertSame('QA-01', $response->json('rows.0.fields')['Admission no.']);
        $this->get(self::PATH.'/export/xlsx?group=student')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get(self::PATH.'/export/pdf?group=staff')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $superId = DB::table('staff_roles')->where('role_id', 7)->value('staff_id');
        $ref = app(AcademicReference::class)->make('user-status-staff', $superId);
        $this->patchJson(self::PATH, ['group' => 'staff', 'account_ref' => $ref, 'active' => false, 'confirmed' => true])->assertNotFound();
        $this->assertDatabaseHas('staff', ['id' => $superId, 'is_active' => 1]);
        DB::table('sch_settings')->update(['guardian_name' => 0]);
        $this->getJson(self::PATH.'?group=parent')->assertForbidden();
    }

    public function test_view_permission_does_not_allow_disabling_accounts(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $this->fixtures();
        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->delete();
        $this->getJson(self::PATH)->assertForbidden();
        $category = DB::table('permission_category')->where('short_code', 'user_status')->first();
        DB::table('roles_permissions')->insert(['role_id' => 2, 'perm_cat_id' => $category->id, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $row = $this->getJson(self::PATH)->assertOk()->assertJsonPath('rows.0.can_change', false)->json('rows.0');
        $this->patchJson(self::PATH, ['group' => 'student', 'account_ref' => $row['ref'], 'active' => false, 'confirmed' => true])->assertForbidden();
        $this->assertDatabaseHas('portal_users', ['id' => 11, 'is_active' => 'yes']);
    }
}
