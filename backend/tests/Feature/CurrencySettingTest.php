<?php

namespace Tests\Feature;

use App\Services\Academics\AcademicReference;
use Illuminate\Support\Facades\DB;

class CurrencySettingTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/currency';

    public function test_currency_settings_and_financial_safety(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        DB::table('sch_settings')->insert(['id' => 1, 'currency' => '150', 'currency_symbol' => '$']);
        $list = $this->getJson(self::PATH)->assertOk()->assertJsonPath('base_locked', false)->json('currencies');
        $usd = collect($list)->firstWhere('code', 'USD');
        $inr = collect($list)->firstWhere('code', 'INR');
        $this->assertTrue($usd['base']);
        $this->assertTrue($usd['enabled']);
        $this->assertArrayNotHasKey('id', $usd);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $usd['ref'], 'operation' => 'enabled', 'enabled' => false])->assertConflict();
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $inr['ref'], 'operation' => 'base'])->assertUnprocessable();
        $this->patchJson(self::PATH, ['confirmed' => false, 'currency_ref' => $inr['ref'], 'operation' => 'enabled', 'enabled' => true])->assertUnprocessable();
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $inr['ref'], 'operation' => 'details', 'symbol' => 'Rs', 'rate' => '0'])->assertUnprocessable();
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $inr['ref'], 'operation' => 'details', 'symbol' => 'Rs', 'rate' => '83.25'])->assertOk();
        $this->assertDatabaseHas('currencies', ['id' => 68, 'base_price' => '83.25', 'symbol' => 'Rs']);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $usd['ref'], 'operation' => 'details', 'symbol' => 'US$', 'rate' => '99'])->assertOk();
        $this->assertDatabaseHas('currencies', ['id' => 150, 'base_price' => '1']);
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'currency_symbol' => 'US$']);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $inr['ref'], 'operation' => 'enabled', 'enabled' => true])->assertOk();
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $inr['ref'], 'operation' => 'base'])->assertOk();
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'currency' => '68', 'currency_symbol' => 'Rs']);
        $this->assertDatabaseHas('currencies', ['id' => 68, 'base_price' => '1']);
        DB::table('income')->insert(['amount' => 100]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('base_locked', true);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $usd['ref'], 'operation' => 'base'])->assertConflict();
        $this->assertDatabaseHas('income', ['amount' => 100]);
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'currency' => '68']);
        DB::table('staff')->update(['currency_id' => 150]);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => $usd['ref'], 'operation' => 'enabled', 'enabled' => false])->assertConflict();
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => '68', 'operation' => 'base'])->assertNotFound();
    }

    public function test_currency_view_does_not_grant_financial_edits(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
        DB::table('staff_roles')->update(['role_id' => 2]);
        DB::table('roles_permissions')->where('role_id', 2)->delete();
        $this->getJson(self::PATH)->assertForbidden();
        $this->patchJson(self::PATH, ['confirmed' => true])->assertForbidden();
        $category = DB::table('permission_category')->where('short_code', 'currency')->first();
        DB::table('roles_permissions')->insert(['role_id' => 2, 'perm_cat_id' => $category->id, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('can_edit', false);
        $this->patchJson(self::PATH, ['confirmed' => true, 'currency_ref' => app(AcademicReference::class)->make('currency', 68), 'operation' => 'enabled', 'enabled' => true])->assertForbidden();
    }
}
