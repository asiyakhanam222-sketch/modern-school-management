<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemUpdateController extends Controller
{
    public function __construct(private AcademicContext $context) {}

    public function index(): JsonResponse
    {
        $identity = $this->context->policy->user();
        abort_unless($identity['portal'] === 'staff' && in_array('*', $identity['permissions'], true), 403);

        $migrationFiles = collect(glob(database_path('migrations/*.php')) ?: [])
            ->map(fn ($file) => pathinfo($file, PATHINFO_FILENAME))->sort()->values();
        $migrationTable = config('database.migrations.table', 'migrations');
        $hasRepository = Schema::hasTable($migrationTable) && Schema::hasColumn($migrationTable, 'migration');
        $applied = $hasRepository ? DB::table($migrationTable)->pluck('migration') : collect();
        $pending = $hasRepository ? $migrationFiles->diff($applied)->values()->all() : null;
        $frontend = $this->frontendVersions();

        return response()->json([
            'framework' => app()->version(),
            'php' => PHP_VERSION,
            'php_supported' => PHP_MAJOR_VERSION === 8 && version_compare(PHP_VERSION, '8.3.0', '>='),
            'frontend' => $frontend,
            'database_driver' => DB::connection()->getDriverName(),
            'migration_repository' => $hasRepository,
            'migration_files' => $migrationFiles->count(),
            'applied_migrations' => $hasRepository ? $applied->count() : null,
            'pending_migrations' => $pending,
            'extensions' => collect(['pdo', 'pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'gd', 'zip', 'intl', 'curl'])
                ->map(fn ($name) => ['name' => $name, 'loaded' => extension_loaded($name)])->all(),
            'limits' => [
                'memory_limit' => ini_get('memory_limit'),
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'post_max_size' => ini_get('post_max_size'),
                'max_execution_time' => ini_get('max_execution_time'),
            ],
            'legacy_auto_update_supported' => false,
            'remote_release_checked' => false,
            'checked_at' => now()->toIso8601String(),
        ]);
    }

    private function frontendVersions(): ?array
    {
        $manifestPath = base_path('../frontend/package.json');
        $lockPath = base_path('../frontend/package-lock.json');
        if (! is_file($manifestPath) || ! is_file($lockPath)) {
            return null;
        }
        $manifest = json_decode(file_get_contents($manifestPath), true);
        $lock = json_decode(file_get_contents($lockPath), true);
        if (! is_array($manifest) || ! is_array($lock)) {
            return null;
        }

        return [
            'application' => $manifest['version'] ?? null,
            'next' => $lock['packages']['node_modules/next']['version'] ?? null,
            'react' => $lock['packages']['node_modules/react']['version'] ?? null,
            'tailwind' => $lock['packages']['node_modules/tailwindcss']['version'] ?? null,
        ];
    }
}
