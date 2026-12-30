<?php

namespace Tests\Feature;

use App\Services\Academics\AcademicReference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FrontCmsSettingTest extends SchoolTestCase
{
    private function payload(string $revision): array
    {
        return [
            'revision' => $revision,
            'confirmed' => true,
            'theme' => 'default',
            'is_active_front_cms' => true,
            'is_active_sidebar' => true,
            'is_active_rtl' => false,
            'sidebar_options' => '["news","complain"]',
            'contact_us_email' => 'office@example.test',
            'complain_form_email' => 'complaints@example.test',
            'footer_text' => 'School website',
            'cookie_consent' => 'This site uses cookies.',
            'google_analytics' => 'G-ABCDEF1234',
            'whatsapp_url' => 'https://example.test/whatsapp',
            'fb_url' => 'https://example.test/facebook',
            'twitter_url' => 'https://example.test/twitter',
            'youtube_url' => 'https://example.test/youtube',
            'google_plus' => 'https://example.test/google',
            'linkedin_url' => 'https://example.test/linkedin',
            'instagram_url' => 'https://example.test/instagram',
            'pinterest_url' => 'https://example.test/pinterest',
        ];
    }

    public function test_legacy_settings_and_all_themes_secure_uploads(): void
    {
        Storage::fake('local');
        $this->admin();
        $path = '/api/system-settings/front-cms';
        $this->getJson($path)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        $initial = $this->getJson($path)->assertOk()->assertJsonCount(6, 'themes')->assertJsonCount(8, 'social')
            ->assertJsonPath('configured', false)->assertJsonPath('school_configured', false)->json();
        $payload = $this->payload($initial['revision']);
        $this->postJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['theme' => 'unknown']))->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['google_analytics' => '<script>alert(1)</script>']))->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['fb_url' => 'javascript:alert(1)']))->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['sidebar_options' => '["invalid"]']))->assertUnprocessable();
        $this->postJson($path, array_replace($payload, ['contact_us_email' => 'invalid']))->assertUnprocessable();
        $this->post($path, $payload + ['logo' => UploadedFile::fake()->create('logo.png', 10, 'text/plain')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($path, $payload + ['logo' => UploadedFile::fake()->image('logo.png', 369, 76), 'fav_icon' => UploadedFile::fake()->image('favicon.png', 32, 32)], ['Accept' => 'application/json'])->assertOk();
        $row = DB::table('front_cms_settings')->first();
        Storage::disk('local')->assertExists($row->logo);
        Storage::disk('local')->assertExists($row->fav_icon);
        $this->assertSame('["news","complain"]', $row->sidebar_options);
        $this->assertSame('G-ABCDEF1234', $row->google_analytics);
        $this->postJson($path, $payload)->assertConflict();
        foreach (['default', 'yellow', 'darkgray', 'bold_blue', 'shadow_white', 'material_pink'] as $theme) {
            $state = $this->getJson($path)->assertOk()->json();
            $this->assertStringStartsWith('data:image/png;base64,', $state['logo']);
            $this->assertStringStartsWith('data:image/png;base64,', $state['fav_icon']);
            $this->postJson($path, array_replace($payload, ['theme' => $theme, 'revision' => $state['revision'], 'is_active_rtl' => true]))->assertOk();
            $this->assertDatabaseHas('front_cms_settings', ['theme' => $theme, 'is_active_rtl' => 1, 'logo' => $row->logo, 'fav_icon' => $row->fav_icon]);
        }
        $this->assertSame(1, DB::table('front_cms_settings')->count());
        // The new configuration never automatically initializes or overwrites General Settings.
        $this->assertSame(0, DB::table('sch_settings')->count());
    }

    public function test_only_enabled_language_can_change_and_legacy_script_is_preserved_inertly(): void
    {
        $this->admin();
        DB::table('languages')->insert([
            ['id' => 901, 'language' => 'QA English', 'short_code' => 'en', 'is_rtl' => 0],
            ['id' => 902, 'language' => 'QA Arabic', 'short_code' => 'ar', 'is_rtl' => 1],
            ['id' => 903, 'language' => 'QA disabled', 'short_code' => 'xx', 'is_rtl' => 0],
        ]);
        DB::table('sch_settings')->insert(['id' => 1, 'name' => 'QA School', 'lang_id' => 901, 'languages' => '[901,902]']);
        DB::table('front_cms_settings')->insert(['theme' => 'default', 'google_analytics' => '<script>legacy</script>']);
        $this->carry($this->login()->assertOk());
        $path = '/api/system-settings/front-cms';
        $state = $this->getJson($path)->assertOk()->assertJsonCount(2, 'languages')->assertJsonPath('can_change_language', true)->json();
        $languages = collect($state['languages'])->keyBy('label');
        $ref = app(AcademicReference::class)->make('language', 903);
        $payload = array_replace($this->payload($state['revision']), ['google_analytics' => '<script>legacy</script>']);
        $this->postJson($path, $payload + ['language_ref' => $ref])->assertUnprocessable();
        $this->postJson($path, $payload + ['language_ref' => $languages['QA Arabic']['value']])->assertOk();
        $this->assertDatabaseHas('sch_settings', ['id' => 1, 'lang_id' => 902, 'languages' => '[901,902]']);
        $this->assertDatabaseHas('front_cms_settings', ['google_analytics' => '<script>legacy</script>']);
        $this->getJson($path)->assertOk()->assertJsonPath('values.language_ref', $languages['QA Arabic']['value']);
        DB::table('front_cms_settings')->insert(['theme' => 'yellow']);
        $duplicate = $this->getJson($path)->assertOk()->assertJsonPath('can_edit', false)->json();
        $this->postJson($path, array_replace($payload, ['revision' => $duplicate['revision']]))->assertConflict();
    }
}
