<?php

namespace Tests\Feature;

use App\Services\Academics\AcademicReference;
use Illuminate\Support\Facades\DB;

class LanguageSettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/languages';

    public function test_language_settings_preserve_legacy_preferences_and_protection(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        DB::table('sch_settings')->insert(['id' => 1, 'lang_id' => 4, 'languages' => '[4,5]', 'is_rtl' => 'disabled']);
        $list = $this->getJson(self::PATH)->assertOk()->json('languages');
        $english = collect($list)->firstWhere('name', 'English');
        $arabic = collect($list)->firstWhere('name', 'Arabic');
        $this->assertTrue($english['default']);
        $this->assertTrue($english['enabled']);
        $this->assertTrue($english['built_in']);
        $this->assertTrue($english['assigned']);
        $this->assertArrayNotHasKey('id', $english);
        $this->postJson(self::PATH, ['confirmed' => true, 'name' => 'English', 'short_code' => 'en', 'country_code' => 'us'])->assertUnprocessable();
        $this->postJson(self::PATH, ['confirmed' => true, 'name' => '../Test', 'short_code' => 'en', 'country_code' => 'us'])->assertUnprocessable();
        $this->postJson(self::PATH, ['confirmed' => false, 'name' => 'QA Language', 'short_code' => 'en', 'country_code' => 'in'])->assertUnprocessable();
        $ref = $this->postJson(self::PATH, ['confirmed' => true, 'name' => 'QA Language', 'short_code' => 'en-QA', 'country_code' => 'in'])->assertOk()->json('ref');
        $id = app(AcademicReference::class)->resolve('language', $ref);
        $this->assertDatabaseHas('languages', ['id' => $id, 'language' => 'QA Language', 'short_code' => 'en-qa', 'country_code' => 'in']);
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $id, 'operation' => 'default'])->assertUnprocessable();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $ref, 'operation' => 'default'])->assertUnprocessable();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $ref, 'operation' => 'country', 'country_code' => 'gb'])->assertOk();
        $this->assertDatabaseHas('languages', ['id' => $id, 'country_code' => 'gb']);
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $ref, 'operation' => 'enabled', 'enabled' => true])->assertOk();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $arabic['ref'], 'operation' => 'rtl', 'rtl' => true])->assertOk();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $arabic['ref'], 'operation' => 'default'])->assertOk();
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'lang_id' => 5, 'is_rtl' => 'enabled']);
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $arabic['ref'], 'operation' => 'enabled', 'enabled' => false])->assertConflict();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $english['ref'], 'operation' => 'enabled', 'enabled' => false])->assertConflict();
        $this->deleteJson(self::PATH, ['confirmed' => true, 'language_ref' => $arabic['ref']])->assertConflict();
        $this->patchJson(self::PATH, ['confirmed' => true, 'language_ref' => $english['ref'], 'operation' => 'default'])->assertOk();
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'lang_id' => 4, 'is_rtl' => 'disabled']);
        $this->deleteJson(self::PATH, ['confirmed' => true, 'language_ref' => $ref])->assertOk();
        $this->assertDatabaseMissing('languages', ['id' => $id]);
        $this->assertNotContains($id, json_decode(DB::table('sch_settings')->value('languages'), true));
        $this->getJson(self::PATH)->assertOk()->assertJsonFragment(['name' => 'English', 'default' => true]);
    }

    public function test_language_actions_require_permissions_and_confirmations(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->delete();
        $this->getJson(self::PATH)->assertForbidden();
        $this->postJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $this->patchJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $this->deleteJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $category = DB::table('permission_category')->where('short_code', 'languages')->first();
        DB::table('roles_permissions')->insert(['role_id' => 2, 'perm_cat_id' => $category->id, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('can_edit', false);
        $this->postJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $this->patchJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $this->deleteJson(self::PATH, ['confirmed' => true])->assertForbidden();
    }
}
