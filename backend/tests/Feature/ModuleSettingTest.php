<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SchoolAccess;
use Illuminate\Support\Facades\DB;

class ModuleSettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/modules';

    public function test_module_switches_control_real_permissions_and_protect_core(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $result = $this->getJson(self::PATH)->assertOk()->json();
        $this->assertContains('fees_collection', array_column($result['staff'], 'code'));
        $this->assertNotContains('system_settings', array_column($result['staff'], 'code'));
        $this->assertNotContains('class_timetable', array_column($result['student'], 'code'));
        $this->assertContains('fees', array_column($result['parent'], 'code'));

        DB::table('portal_users')->insert([
            ['id' => 101, 'role' => 'student', 'user_id' => 201, 'username' => 'qa-student', 'is_active' => 'yes'],
            ['id' => 102, 'role' => 'parent', 'user_id' => 0, 'username' => 'qa-parent', 'is_active' => 'yes'],
        ]);
        DB::table('students')->insert(['id' => 201, 'parent_id' => 102, 'firstname' => 'QA', 'lastname' => 'Student', 'is_active' => 'yes']);
        $student = new User(['name' => 'Student', 'email' => 'student@example.test']);
        $student->portal_user_id = 101;
        $parent = new User(['name' => 'Parent', 'email' => 'parent@example.test']);
        $parent->portal_user_id = 102;
        $access = app(SchoolAccess::class);
        $this->assertContains('fees.view', $access->context($student)['permissions']);
        $this->assertContains('fees.view', $access->context($parent)['permissions']);
        $staff = (array) DB::table('staff')->first();
        unset($staff['id']);
        $staff['employee_id'] = 'QA-MODULE';
        $staff['email'] = 'staff@example.test';
        $staffId = DB::table('staff')->insertGetId($staff);
        DB::table('staff_roles')->insert(['staff_id' => $staffId, 'role_id' => 2, 'is_active' => 1]);
        $staffUser = new User(['name' => 'Staff', 'email' => 'staff@example.test']);
        $staffUser->staff_id = $staffId;
        $category = DB::table('permission_category')->where('perm_group_id', 2)->first();
        DB::table('roles_permissions')->where('role_id', 2)->where('perm_cat_id', $category->id)->delete();
        DB::table('roles_permissions')->insert(['role_id' => 2, 'perm_cat_id' => $category->id, 'can_view' => 1]);
        $grant = $category->short_code.'.view';
        $this->assertContains($grant, $access->context($staffUser)['permissions']);

        $payload = ['portal' => 'staff', 'code' => 'fees_collection', 'enabled' => false, 'confirmed' => true];
        $this->patchJson(self::PATH, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->patchJson(self::PATH, array_replace($payload, ['code' => 'system_settings']))->assertNotFound();
        $this->patchJson(self::PATH, $payload)->assertOk();
        $this->assertNotContains($grant, $access->context($staffUser)['permissions']);
        $this->assertNotContains('fees.view', $access->context($student)['permissions']);
        $this->assertNotContains('fees.view', $access->context($parent)['permissions']);
        $studentPayload = ['portal' => 'student', 'code' => 'fees', 'enabled' => true, 'confirmed' => true];
        $this->patchJson(self::PATH, $studentPayload)->assertUnprocessable();
        $this->patchJson(self::PATH, array_replace($payload, ['enabled' => true]))->assertOk();
        $this->assertContains($grant, $access->context($staffUser)['permissions']);
        $this->assertContains('fees.view', $access->context($student)['permissions']);
        $this->assertContains('fees.view', $access->context($parent)['permissions']);
        $this->patchJson(self::PATH, array_replace($studentPayload, ['enabled' => false]))->assertOk();
        $this->assertNotContains('fees.view', $access->context($student)['permissions']);
        $this->assertContains('fees.view', $access->context($parent)['permissions']);
        $this->patchJson(self::PATH, array_replace($studentPayload, ['code' => 'class_timetable']))->assertNotFound();
        $this->assertDatabaseHas('permission_group', ['short_code' => 'system_settings', 'is_active' => 1]);
        $this->assertDatabaseHas('logs', ['action' => 'Update', 'message' => 'System Settings / Modules / student / Fees: disabled']);
        DB::table('staff_roles')->where('role_id', 7)->update(['role_id' => 2]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->patchJson(self::PATH, $payload)->assertForbidden();
    }
}
