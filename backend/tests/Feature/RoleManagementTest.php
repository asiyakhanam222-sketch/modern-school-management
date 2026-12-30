<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Academics\AcademicReference;
use App\Services\SchoolAccess;
use Illuminate\Support\Facades\DB;

class RoleManagementTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/roles';

    public function test_role_crud_matrix_export_and_protected_roles(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $list = $this->getJson(self::PATH)->assertOk()->assertJsonCount(6, 'roles')->json('roles');
        $super = collect($list)->firstWhere('super_admin', true);
        $this->getJson(self::PATH.'/detail?role_ref='.$super['ref'])->assertOk()->assertJsonCount(244, 'categories');
        $this->patchJson(self::PATH, ['role_ref' => $super['ref'], 'name' => 'Changed', 'confirmed' => true])->assertForbidden();
        $this->deleteJson(self::PATH, ['role_ref' => $super['ref'], 'confirmed' => true])->assertForbidden();
        $this->postJson(self::PATH, ['name' => 'Admin', 'confirmed' => true])->assertUnprocessable();
        $this->postJson(self::PATH, ['name' => 'QA Custom', 'confirmed' => false])->assertUnprocessable();
        $this->postJson(self::PATH, ['name' => 'QA Custom', 'confirmed' => true])->assertOk();
        $this->postJson(self::PATH, ['name' => 'qa custom', 'confirmed' => true])->assertUnprocessable();
        $role = collect($this->getJson(self::PATH)->assertOk()->json('roles'))->firstWhere('name', 'QA Custom');
        $this->assertArrayNotHasKey('id', $role);
        $ref = $role['ref'];
        $id = DB::table('roles')->where('name', 'QA Custom')->value('id');
        $this->getJson(self::PATH.'/detail?role_ref='.$id)->assertNotFound();
        $this->patchJson(self::PATH, ['role_ref' => $ref, 'name' => 'QA Updated', 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('roles', ['id' => $id, 'name' => 'QA Updated', 'is_system' => 0, 'is_superadmin' => 0]);
        $detail = $this->getJson(self::PATH.'/detail?role_ref='.$ref)->assertOk()->assertJsonCount(244, 'categories')->json();
        $this->assertDatabaseMissing('roles_permissions', ['role_id' => $id]);
        $category = collect($detail['categories'])->first(fn ($item) => $item['actions']['view']['editable']);
        $change = ['category_ref' => $category['ref'], 'action' => 'view', 'granted' => true];
        $payload = ['role_ref' => $ref, 'revision' => $detail['revision'], 'changes' => [$change], 'confirmed' => true];
        $this->patchJson(self::PATH.'/grants', $payload)->assertOk();
        $this->assertDatabaseHas('roles_permissions', ['role_id' => $id, 'can_view' => 1]);
        $this->patchJson(self::PATH.'/grants', $payload)->assertConflict();
        $current = $this->getJson(self::PATH.'/detail?role_ref='.$ref)->assertOk()->json();
        $this->assertTrue(collect($current['categories'])->firstWhere('ref', $category['ref'])['actions']['view']['granted']);
        $payload['revision'] = $current['revision'];
        $payload['changes'][0]['granted'] = false;
        $this->patchJson(self::PATH.'/grants', $payload)->assertOk();
        $this->assertDatabaseHas('roles_permissions', ['role_id' => $id, 'can_view' => 0]);
        $this->patchJson(self::PATH.'/grants', array_replace($payload, ['role_ref' => $super['ref']]))->assertForbidden();
        $this->get(self::PATH.'/export/xlsx?search=QA')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->get(self::PATH.'/export/pdf?search=QA')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        DB::table('events')->insert(['role_id' => $id]);
        $this->deleteJson(self::PATH, ['role_ref' => $ref, 'confirmed' => true])->assertConflict();
        DB::table('events')->where('role_id', $id)->delete();
        $this->deleteJson(self::PATH, ['role_ref' => $ref, 'confirmed' => true])->assertOk();
        $this->assertDatabaseMissing('roles', ['id' => $id]);
        $this->assertDatabaseMissing('roles_permissions', ['role_id' => $id]);
    }

    public function test_duplicate_grants_match_runtime_and_disabled_actions_are_rejected(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        $reference = app(AcademicReference::class);
        $roleRef = $reference->make('school-role', 1);
        $categoryRef = $reference->make('role-permission-category', 109);
        $detail = $this->getJson(self::PATH.'/detail?role_ref='.$roleRef)->assertOk()->json();
        $category = collect($detail['categories'])->firstWhere('ref', $categoryRef);
        $this->assertFalse($category['actions']['delete']['editable']);
        $payload = [
            'role_ref' => $roleRef,
            'revision' => $detail['revision'],
            'confirmed' => true,
            'changes' => [['category_ref' => $categoryRef, 'action' => 'delete', 'granted' => true]],
        ];
        $this->patchJson(self::PATH.'/grants', $payload)->assertUnprocessable();
        $payload['changes'][0]['action'] = 'view';
        $payload['changes'][0]['granted'] = false;
        $this->patchJson(self::PATH.'/grants', $payload)->assertOk();
        $this->assertSame(2, DB::table('roles_permissions')->where('role_id', 1)->where('perm_cat_id', 109)->where('can_view', 0)->count());
        DB::table('staff_roles')->update(['role_id' => 1]);
        $this->getJson('/api/user')->assertOk()->assertJsonMissing(['permissions' => ['*']]);
        $user = User::whereNotNull('staff_id')->firstOrFail();
        $context = app(SchoolAccess::class)->context($user);
        $this->assertNotContains('apply_leave.view', $context['permissions']);
    }

    public function test_non_super_admin_cannot_manage_roles(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        DB::table('staff_roles')->update(['role_id' => 2]);
        $ref = app(AcademicReference::class)->make('school-role', 1);
        $this->getJson(self::PATH)->assertForbidden();
        $this->getJson(self::PATH.'/detail?role_ref='.$ref)->assertForbidden();
        $this->postJson(self::PATH, ['name' => 'Unauthorized', 'confirmed' => true])->assertForbidden();
        $this->patchJson(self::PATH, ['role_ref' => $ref, 'name' => 'Unauthorized', 'confirmed' => true])->assertForbidden();
        $this->deleteJson(self::PATH, ['role_ref' => $ref, 'confirmed' => true])->assertForbidden();
        $this->patchJson(self::PATH.'/grants', [])->assertForbidden();
        $this->get(self::PATH.'/export/pdf')->assertForbidden();
    }
}
