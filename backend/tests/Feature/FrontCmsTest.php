<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class FrontCmsTest extends SchoolTestCase
{
    private function path(string $path, array $query = []): string
    {
        return '/api/front-cms/'.$path.($query ? '?'.http_build_query($query) : '');
    }

    private function loginAdmin(): void
    {
        $this->admin();
        $this->carry($this->login()->assertOk());
    }

    public function test_media_and_content_crud_with_dynamic_assets_and_banners(): void
    {
        Storage::fake('local');
        $this->loginAdmin();
        $this->getJson($this->path('media'))->assertOk()->assertJsonPath('total', 0);
        $bad = UploadedFile::fake()->create('script.php', 2, 'text/x-php');
        $this->post($this->path('media/upload'), ['confirmed' => '1', 'files' => [$bad]], ['Accept' => 'application/json'])->assertUnprocessable();
        $image = UploadedFile::fake()->image('banner.png', 80, 60);
        $ref = $this->post($this->path('media/upload'), ['confirmed' => '1', 'files' => [$image]], ['Accept' => 'application/json'])->assertOk()->json('refs.0');
        $this->getJson($this->path('media', ['type' => 'image/', 'q' => 'banner']))->assertOk()->assertJsonPath('rows.0.ref', $ref)->assertJsonMissingPath('rows.0.id');
        $this->get($this->path('media/file', ['ref' => $ref]))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($this->path('media/file', ['ref' => '1']))->assertNotFound();
        $this->postJson($this->path('media/video'), ['confirmed' => true, 'video_url' => 'https://example.org/watch?v=abcdefghijk'])->assertUnprocessable();
        $video = $this->postJson($this->path('media/video'), ['confirmed' => true, 'video_url' => 'https://youtu.be/abcdefghijk', 'title' => 'QA video'])->assertOk()->json('ref');
        $this->getJson($this->path('media', ['type' => 'video']))->assertOk()->assertJsonPath('rows.0.video_url', 'https://www.youtube.com/watch?v=abcdefghijk');

        foreach (['events', 'gallery', 'news', 'pages'] as $kind) {
            $input = [
                'confirmed' => true, 'title' => 'QA '.$kind, 'description' => '<p><strong>Content</strong><script>alert(1)</script><img data-media-ref="'.$ref.'" onerror="alert(1)"></p>',
                'meta_title' => 'SEO title', 'meta_keyword' => 'school,test', 'meta_description' => 'Description', 'sidebar' => true,
                'feature_ref' => $ref, 'media_refs' => [$ref],
                'event_start' => '2026-12-01', 'event_end' => '2026-12-02', 'event_venue' => 'Hall',
                'date' => '2026-12-01', 'category' => 'gallery',
            ];
            $path = 'content/'.$kind;
            $this->postJson($this->path($path), ['confirmed' => false] + $input)->assertUnprocessable();
            $record = $this->postJson($this->path($path), $input)->assertOk()->json('ref');
            $res = $this->getJson($this->path($path, ['q' => 'QA']))->assertOk()->assertJsonPath('total', 1)
                ->assertJsonPath('rows.0.ref', $record)->assertJsonPath('rows.0.feature.ref', $ref)->assertJsonPath('rows.0.sidebar', true)
                ->assertJsonPath('rows.0.meta_title', 'SEO title')->assertJsonMissingPath('rows.0.id');
            $this->assertStringNotContainsString('script', $res->json('rows.0.description'));
            $this->assertStringNotContainsString('onerror', $res->json('rows.0.description'));
            if ($kind === 'gallery' || $kind === 'events') {
                $res->assertJsonPath('rows.0.images.0.ref', $ref);
            }
            if ($kind === 'pages') {
                $res->assertJsonPath('rows.0.category', 'gallery');
            }
            if ($kind === 'events') {
                $res->assertJsonPath('rows.0.event_venue', 'Hall');
            }
            $this->deleteJson($this->path('media', ['ref' => $ref]), ['confirmed' => true])->assertUnprocessable();
            $this->postJson($this->path($path, ['ref' => $record]), ['title' => 'Updated', 'feature_ref' => null, 'remove_feature' => true] + $input)->assertOk();
            $this->getJson($this->path($path, ['q' => 'Updated']))->assertOk()->assertJsonPath('rows.0.title', 'Updated')->assertJsonPath('rows.0.feature', null);
            $this->deleteJson($this->path($path, ['ref' => '1']), ['confirmed' => true])->assertNotFound();
            $this->deleteJson($this->path($path, ['ref' => $record]), ['confirmed' => true])->assertOk();
            $this->getJson($this->path($path))->assertOk()->assertJsonPath('total', 0);
        }
        $this->postJson($this->path('banners'), ['confirmed' => true, 'media_refs' => [$ref]])->assertOk();
        $this->postJson($this->path('banners'), ['confirmed' => true, 'media_refs' => [$ref]])->assertOk();
        $this->getJson($this->path('banners'))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.ref', $ref);
        $this->deleteJson($this->path('media', ['ref' => $ref]), ['confirmed' => true])->assertUnprocessable();
        $this->deleteJson($this->path('banners', ['ref' => $ref]), ['confirmed' => true])->assertOk();
        $this->getJson($this->path('banners'))->assertOk()->assertJsonPath('total', 0);
        $this->deleteJson($this->path('media', ['ref' => $ref]), ['confirmed' => true])->assertOk();
        $this->deleteJson($this->path('media', ['ref' => $video]), ['confirmed' => true])->assertOk();
        $this->assertCount(0, Storage::disk('local')->allFiles('front-cms/media'));
    }

    public function test_menu_groups_items_hierarchy_and_page_link_protection(): void
    {
        $this->loginAdmin();
        $group = $this->postJson($this->path('menus'), ['confirmed' => true, 'name' => 'QA menu', 'description' => 'School menu'])->assertOk()->json('ref');
        $page = $this->postJson($this->path('content/pages'), ['confirmed' => true, 'title' => 'QA page', 'description' => '<p>Content</p>', 'category' => 'standard', 'sidebar' => false])->assertOk()->json('ref');
        $base = ['confirmed' => true, 'menu_ref' => $group, 'external' => false, 'open_new_tab' => false];
        $parent = $this->postJson($this->path('menus/items'), ['name' => 'Parent', 'page_ref' => $page] + $base)->assertOk()->json('ref');
        $child = $this->postJson($this->path('menus/items'), ['name' => 'Child', 'parent_ref' => $parent, 'external' => true, 'external_url' => 'https://example.test', 'open_new_tab' => true] + $base)->assertOk()->json('ref');
        $second = $this->postJson($this->path('menus/items'), ['name' => 'Second'] + $base)->assertOk()->json('ref');
        $this->getJson($this->path('menus', ['menu' => $group]))->assertOk()->assertJsonPath('total', 3)->assertJsonPath('rows.0.page_ref', $page)->assertJsonPath('rows.1.parent_ref', $parent)->assertJsonMissingPath('rows.0.id');
        $this->deleteJson($this->path('content/pages', ['ref' => $page]), ['confirmed' => true])->assertUnprocessable();
        $this->postJson($this->path('menus/items'), ['name' => 'Cycle', 'parent_ref' => $child] + $base)->assertUnprocessable();
        $this->postJson($this->path('menus/items', ['ref' => $child]), ['name' => 'Unsafe', 'external' => true, 'external_url' => 'javascript:alert(1)'] + $base)->assertUnprocessable();
        $sort = ['confirmed' => true, 'menu_ref' => $group, 'rows' => [['ref' => $second], ['ref' => $parent], ['ref' => $child, 'parent_ref' => $parent]]];
        $this->postJson($this->path('menus/reorder'), $sort)->assertOk();
        $this->getJson($this->path('menus', ['menu' => $group]))->assertOk()->assertJsonPath('rows.0.ref', $second);
        $this->deleteJson($this->path('menus', ['ref' => $group]), ['confirmed' => true])->assertUnprocessable();
        $this->deleteJson($this->path('menus/items', ['ref' => $parent]), ['confirmed' => true, 'menu_ref' => $group])->assertOk();
        $this->getJson($this->path('menus', ['menu' => $group]))->assertOk()->assertJsonPath('rows.1.parent_ref', null);
        $this->deleteJson($this->path('content/pages', ['ref' => $page]), ['confirmed' => true])->assertOk();
        foreach ([$child, $second] as $item) {
            $this->deleteJson($this->path('menus/items', ['ref' => $item]), ['confirmed' => true, 'menu_ref' => $group])->assertOk();
        }
        $this->deleteJson($this->path('menus', ['ref' => $group]), ['confirmed' => true])->assertOk();
    }

    public function test_exact_staff_permissions_and_picker_access(): void
    {
        $this->admin();
        DB::table('staff_roles')->update(['role_id' => 1]);
        DB::table('roles_permissions')->where('role_id', 1)->update(['can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $event = DB::table('permission_category')->where('short_code', 'event')->value('id');
        DB::table('roles_permissions')->updateOrInsert(['role_id' => 1, 'perm_cat_id' => $event], ['can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $this->carry($this->login()->assertOk());
        $this->getJson($this->path('content/events'))->assertOk()->assertJsonPath('actions', []);
        $this->getJson($this->path('media', ['picker' => '1', 'type' => 'image/']))->assertOk()->assertJsonPath('actions', []);
        $this->getJson($this->path('media'))->assertForbidden();
        $this->getJson($this->path('content/gallery'))->assertForbidden();
        $this->getJson($this->path('menus'))->assertForbidden();
        $this->postJson($this->path('content/events'), ['confirmed' => true])->assertForbidden();
        $this->postJson($this->path('media/video'), ['confirmed' => true])->assertForbidden();
        $this->deleteJson($this->path('content/events', ['ref' => '1']), ['confirmed' => true])->assertForbidden();
    }

    public function test_student_portal_cannot_access_cms_routes(): void
    {
        $this->loginAdmin();
        DB::table('sch_settings')->updateOrInsert(['id' => 1], ['name' => 'QA School', 'session_id' => 22, 'student_panel_login' => 1]);
        DB::table('students')->insert(['id' => 1, 'firstname' => 'QA', 'is_active' => 'yes']);
        DB::table('portal_users')->insert(['id' => 3, 'user_id' => 1, 'username' => 'student', 'role' => 'student', 'is_active' => 'yes']);
        $user = new User;
        $user->portal_user_id = 3;
        $user->email = 'student@example.test';
        $user->password = Hash::make($this->secret);
        $user->name = 'student';
        $user->save();
        $this->carry($this->postJson('/api/logout')->assertOk());
        $this->carry($this->login('student', 'student')->assertOk());
        foreach (['content/events', 'content/news', 'content/pages', 'content/gallery', 'media', 'media/file', 'menus', 'banners'] as $path) {
            $this->getJson($this->path($path))->assertForbidden();
        }
        foreach (['content/events', 'media/upload', 'media/video', 'menus', 'menus/items', 'menus/reorder', 'banners'] as $path) {
            $this->postJson($this->path($path), [])->assertForbidden();
        }
    }
}
