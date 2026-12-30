<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class SidebarMenuTest extends SchoolTestCase
{
    public function test_menu_changes_use_legacy_metadata_and_never_change_permissions_or_routes(): void
    {
        $this->admin();
        $endpoint = '/api/system-settings/sidebar-menu';
        $this->getJson($endpoint)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($endpoint)->assertOk()->assertJsonCount(25, 'groups')->assertJsonCount(163, 'items')->json();
        $this->assertDatabaseCount('sidebar_menus', 0);
        $this->assertDatabaseCount('sidebar_sub_menus', 0);
        $this->getJson('/api/navigation/preferences')->assertOk()->assertJsonCount(25, 'groups')->assertJsonCount(163, 'items');
        $this->patchJson($endpoint, ['kind' => 'group', 'id' => 1, 'label' => 'Reception'])->assertUnprocessable();
        $this->patchJson($endpoint, ['kind' => 'group', 'id' => 1, 'label' => 'Reception', 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('sidebar_menus', ['id' => 1, 'menu' => 'Reception', 'lang_key' => 'front_office']);
        $this->patchJson($endpoint, ['kind' => 'group', 'id' => 1, 'visible' => false, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('sidebar_menus', ['id' => 1, 'sidebar_display' => 0]);
        $this->patchJson($endpoint, ['kind' => 'group', 'id' => 27, 'visible' => false, 'confirmed' => true])->assertUnprocessable();
        $this->patchJson($endpoint, ['kind' => 'item', 'id' => 999999, 'label' => 'Invalid', 'confirmed' => true])->assertUnprocessable();
        $group = collect($initial['groups'])->firstWhere('id', 1);
        $items = collect($initial['items'])->where('group_id', $group['id'])->pluck('id')->values()->all();
        $this->patchJson($endpoint.'/order', ['kind' => 'item', 'group_id' => 1, 'ids' => array_slice($items, 1), 'confirmed' => true])->assertUnprocessable();
        $reversed = array_reverse($items);
        $this->patchJson($endpoint.'/order', ['kind' => 'item', 'group_id' => 1, 'ids' => $reversed, 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('sidebar_sub_menus', ['id' => $reversed[0], 'sidebar_menu_id' => 1, 'level' => 1]);
        $source = collect($initial['items'])->firstWhere('id', $reversed[0]);
        $this->patchJson($endpoint, ['kind' => 'item', 'id' => $reversed[0], 'label' => 'Updated submenu', 'confirmed' => true])->assertOk();
        $this->assertDatabaseHas('sidebar_sub_menus', ['id' => $reversed[0], 'menu' => 'Updated submenu', 'url' => $source['legacy_path']]);
        $preferences = $this->getJson('/api/navigation/preferences')->assertOk()->json();
        $this->assertFalse(collect($preferences['groups'])->firstWhere('id', 1)['visible']);
        $this->assertSame('Reception', collect($preferences['groups'])->firstWhere('id', 1)['label']);
        $this->assertSame(1, collect($preferences['items'])->firstWhere('id', $reversed[0])['level']);
        $this->patchJson($endpoint, ['kind' => 'item', 'id' => $reversed[0], 'visible' => false, 'confirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('sidebar_menus', 1);
        $this->assertDatabaseCount('sidebar_sub_menus', count($items));
        DB::table('staff_roles')->update(['role_id' => 2]);
        $this->getJson($endpoint)->assertForbidden();
        $this->patchJson($endpoint, ['kind' => 'group', 'id' => 1, 'label' => 'Unauthorized', 'confirmed' => true])->assertForbidden();
        $this->assertDatabaseHas('sidebar_menus', ['id' => 1, 'menu' => 'Reception']);
    }
}
