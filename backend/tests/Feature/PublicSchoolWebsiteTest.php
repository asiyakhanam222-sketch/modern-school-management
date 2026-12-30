<?php

namespace Tests\Feature;

use App\Services\FrontCmsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PublicSchoolWebsiteTest extends SchoolTestCase
{
    public function test_publication_and_asset_scope_are_enforced(): void
    {
        Storage::fake('local');
        $this->getJson('/api/public-school')->assertNotFound();
        DB::table('front_cms_settings')->insert(['is_active_front_cms' => 1, 'is_active_sidebar' => 1, 'sidebar_options' => '["news"]', 'theme' => 'default', 'google_analytics' => 'private-script', 'complain_form_email' => 'private@example.test']);
        DB::table('sch_settings')->insert(['name' => 'QA School', 'online_admission' => 1, 'cron_secret_key' => 'never-public']);
        $this->admin();
        $this->carry($this->login()->assertOk());
        $image = UploadedFile::fake()->image('public.png', 80, 60);
        $private = UploadedFile::fake()->image('private.png', 80, 60);
        $refs = $this->post('/api/front-cms/media/upload', ['confirmed' => '1', 'files' => [$image, $private]], ['Accept' => 'application/json'])->assertOk()->json('refs');
        $body = ['confirmed' => true, 'title' => 'Home', 'description' => '<script>alert(1)</script><p>Welcome</p><img data-media-ref="'.$refs[0].'" alt="Public">', 'category' => 'standard', 'sidebar' => false, 'feature_ref' => $refs[0], 'publish' => true];
        $home = $this->postJson('/api/front-cms/content/pages', $body)->assertOk()->json('ref');
        DB::table('front_cms_pages')->where('slug', 'home')->update(['is_homepage' => 1]);
        $this->postJson('/api/front-cms/content/pages', array_replace($body, ['title' => 'Private page', 'description' => '<p>Private draft</p>', 'feature_ref' => $refs[1], 'publish' => false]))->assertOk();
        $this->postJson('/api/front-cms/content/news', ['confirmed' => true, 'title' => 'Published announcement', 'description' => '<p>News</p>', 'date' => today()->toDateString(), 'sidebar' => false, 'publish' => true])->assertOk();
        $this->postJson('/api/front-cms/banners', ['confirmed' => true, 'media_refs' => [$refs[0]]])->assertOk();
        $menu = DB::table('front_cms_menus')->insertGetId(['menu' => 'Main menu', 'slug' => 'main-menu']);
        $pageId = DB::table('front_cms_pages')->where('slug', 'home')->value('id');
        $draftId = DB::table('front_cms_pages')->where('slug', 'private-page')->value('id');
        DB::table('front_cms_menu_items')->insert([['menu_id' => $menu, 'menu' => 'Home', 'page_id' => $pageId, 'parent_id' => 0, 'weight' => 1], ['menu_id' => $menu, 'menu' => 'Draft', 'page_id' => $draftId, 'parent_id' => 0, 'weight' => 2]]);
        $this->carry($this->postJson('/api/logout')->assertOk());

        $response = $this->getJson('/api/public-school')->assertOk()->assertJsonPath('school.name', 'QA School')->assertJsonPath('school.admission', true)->assertJsonCount(1, 'menu')->assertJsonPath('page.title', 'Home')->assertJsonCount(1, 'news')->assertJsonCount(1, 'banners');
        $this->assertStringNotContainsString('private-script', $response->getContent());
        $this->assertStringNotContainsString('never-public', $response->getContent());
        $this->assertStringNotContainsString('<script', $response->json('page.description'));
        $this->assertStringContainsString('/api/public-school/asset?', $response->json('page.description'));
        $this->get($response->json('page.feature.url'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($response->json('banners.0.url'))->assertOk();
        $this->getJson('/api/public-school?page=private-page')->assertNotFound();
        $this->getJson('/api/public-school?kind=news&read=published-announcement')->assertOk()->assertJsonPath('page.title', 'Published announcement');
        $this->getJson('/api/public-school/asset?'.http_build_query(['kind' => 'pages', 'slug' => 'home', 'ref' => $refs[1]]))->assertNotFound();
        $this->getJson('/api/public-school/asset?'.http_build_query(['kind' => 'banner', 'slug' => 'home', 'ref' => $refs[1]]))->assertNotFound();
        DB::table('front_cms_pages')->where('slug', 'home')->update(['publish' => 0]);
        $this->get($response->json('page.feature.url'))->assertNotFound();
        DB::table('front_cms_settings')->update(['is_active_front_cms' => 0]);
        $this->getJson('/api/public-school')->assertNotFound();
        $this->get($response->json('banners.0.url'))->assertNotFound();
    }

    public function test_public_contact_and_complaint_require_a_published_form_and_single_use_nonce(): void
    {
        DB::table('front_cms_settings')->insert(['is_active_front_cms' => 1]);
        DB::table('front_cms_pages')->insert([
            ['title' => 'Contact', 'slug' => 'contact', 'description' => '<p>Contact the school</p>[form-builder:contact_us]', 'publish' => 1],
            ['title' => 'Complaint', 'slug' => 'complaint', 'description' => '[form-builder:complain]', 'publish' => 1],
            ['title' => 'Draft', 'slug' => 'draft', 'description' => '[form-builder:contact_us]', 'publish' => 0],
        ]);
        $this->getJson('/api/public-school?page=contact')->assertOk()->assertJsonPath('page.form', 'contact_us');
        $this->getJson('/api/public-school/form?slug=draft&form=contact_us')->assertNotFound();
        $this->getJson('/api/public-school/form?slug=contact&form=complain')->assertNotFound();
        $data = ['slug' => 'contact', 'form' => 'contact_us', 'name' => 'QA Parent', 'email' => 'qa@example.test', 'subject' => 'School enquiry', 'description' => 'Please share information.', 'confirmed' => true];
        $contact = $this->getJson('/api/public-school/form?slug=contact&form=contact_us')->assertOk();
        $data['nonce'] = $contact->json('nonce');
        $this->postJson('/api/public-school/form', array_replace($data, ['confirmed' => false]))->assertUnprocessable();
        $this->postJson('/api/public-school/form', $data)->assertOk();
        $this->assertDatabaseHas('visitors_book', ['name' => 'QA Parent', 'source' => 'Online', 'purpose' => 'School enquiry']);
        $this->postJson('/api/public-school/form', $data)->assertStatus(409);
        $this->assertSame(1, DB::table('visitors_book')->count());
        $complaint = $this->getJson('/api/public-school/form?slug=complaint&form=complain')->assertOk();
        $data = array_replace($data, ['slug' => 'complaint', 'form' => 'complain', 'contact_no' => '1234567890', 'nonce' => $complaint->json('nonce')]);
        $this->postJson('/api/public-school/form', $data)->assertOk();
        $this->assertDatabaseHas('complaint', ['name' => 'QA Parent', 'source' => 'Online', 'contact' => '1234567890', 'complaint_type' => 'General']);
        DB::table('front_cms_settings')->update(['is_active_front_cms' => 0]);
        $this->postJson('/api/public-school/form', $data)->assertNotFound();
    }

    public function test_category_pagination_and_future_publication(): void
    {
        DB::table('front_cms_settings')->insert(['is_active_front_cms' => 1]);
        $page = DB::table('front_cms_pages')->insertGetId(['title' => 'News', 'slug' => 'news', 'description' => '<p>News</p>', 'publish' => 1]);
        DB::table('front_cms_page_contents')->insert(['page_id' => $page, 'content_type' => 'notice']);
        for ($index = 1; $index <= 13; $index++) {
            DB::table(FrontCmsService::PROGRAMS)->insert(['title' => 'Article '.$index, 'slug' => 'article-'.$index, 'type' => 'notice', 'publish' => 1]);
        }
        DB::table(FrontCmsService::PROGRAMS)->insert(['title' => 'Scheduled', 'slug' => 'scheduled', 'type' => 'notice', 'publish' => 1, 'publish_date' => today()->addDay()->toDateString()]);
        $this->getJson('/api/public-school?page=news')->assertOk()->assertJsonCount(12, 'list.rows')->assertJsonPath('list.total', 13);
        $this->getJson('/api/public-school?page=news&p=2')->assertOk()->assertJsonPath('list.page', 2)->assertJsonCount(1, 'list.rows');
        $this->getJson('/api/public-school?kind=news&read=scheduled')->assertNotFound();
    }
}
