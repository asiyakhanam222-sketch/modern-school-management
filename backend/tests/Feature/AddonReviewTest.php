<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use ZipArchive;

class AddonReviewTest extends SchoolTestCase
{
    private const PATH = '/api/system-settings/addons';

    private function archive(array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa-addon-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        $upload = new UploadedFile($path, 'qa-addon.zip', 'application/zip', null, true);

        return $upload;
    }

    public function test_catalog_and_package_inspection_does_not_install(): void
    {
        $this->admin();
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->carry($this->login()->assertOk());
        DB::table('addons')->insert(['id' => 1, 'product_id' => 'QA', 'name' => 'QA addon', 'short_name' => 'qa', 'current_version' => '1.0']);
        DB::table('addon_versions')->insert(['addon_id' => 1, 'version' => '2.0', 'version_order' => 2, 'sort_description' => 'QA update']);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('addons.0.legacy_version', '1.0')->assertJsonPath('addons.0.versions.0.version', '2.0');
        $manifest = json_encode(['product_id' => 'QA', 'name' => 'QA addon', 'version' => '2.0']);
        $file = $this->archive(['addon_info.json' => $manifest, 'updater/db.sql' => 'SELECT 1;']);
        try {
            $this->postJson(self::PATH.'/inspect', ['file' => $file])->assertOk()->assertJsonPath('known_product', true)->assertJsonPath('compatible', false)->assertJsonPath('type', 'Updater')->assertJsonPath('version', '2.0');
            $this->assertDatabaseHas('addons', ['id' => 1, 'current_version' => '1.0']);
        } finally {
            @unlink($file->getPathname());
        }
        $unsafe = $this->archive(['addon_info.json' => $manifest, 'installer/file.php' => '<?php echo "fixture";', '../escape.txt' => 'fixture']);
        try {
            $this->postJson(self::PATH.'/inspect', ['file' => $unsafe])->assertUnprocessable();
        } finally {
            @unlink($unsafe->getPathname());
        }
        $mixed = $this->archive(['addon_info.json' => $manifest, 'installer/file.txt' => 'x', 'updater/file.txt' => 'x']);
        try {
            $this->postJson(self::PATH.'/inspect', ['file' => $mixed])->assertUnprocessable();
        } finally {
            @unlink($mixed->getPathname());
        }
        DB::table('staff_roles')->update(['role_id' => 2]);
        $this->getJson(self::PATH)->assertForbidden();
        $this->postJson(self::PATH.'/inspect', [])->assertForbidden();
    }
}
