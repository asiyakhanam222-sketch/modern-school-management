<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class AddonReviewController extends Controller
{
    public function __construct(private AcademicContext $context) {}

    private function authorizeReview(): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('superadmin.view'), 403);
    }

    public function index(): JsonResponse
    {
        $this->authorizeReview();
        $addons = DB::table('addons')->orderBy('product_order')->orderBy('name')
            ->get(['id', 'name', 'description', 'short_name', 'current_version', 'uninstall_version', 'last_update']);
        $versions = DB::table('addon_versions')->whereIn('addon_id', $addons->pluck('id'))
            ->orderByDesc('version_order')->get(['addon_id', 'version', 'sort_description'])->groupBy('addon_id');

        return response()->json(['addons' => $addons->map(fn ($addon) => [
            'name' => $addon->name,
            'code' => $addon->short_name,
            'description' => strip_tags((string) $addon->description),
            'legacy_version' => $addon->current_version,
            'removed_version' => $addon->uninstall_version,
            'last_update' => $addon->last_update,
            'versions' => ($versions->get($addon->id) ?? collect())->map(fn ($version) => [
                'version' => $version->version,
                'description' => strip_tags((string) $version->sort_description),
            ])->values(),
        ])]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    public function inspect(Request $request): JsonResponse
    {
        $this->authorizeReview();
        $request->validate(['file' => 'required|file|mimes:zip|max:20480']);
        $upload = $request->file('file');
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::RDONLY) !== true) {
            $this->invalid('Select a readable ZIP package.');
        }

        try {
            if ($zip->numFiles > 10000 || $zip->numFiles < 1) {
                $this->invalid('The package has an unsupported number of files.');
            }
            $seen = [];
            $manifests = [];
            $expanded = 0;
            $installer = false;
            $updater = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'] ?? '';
                $clean = rtrim($name, '/');
                if ($clean === '' || str_starts_with($clean, '/') || preg_match('/[\\\\:\x00-\x1f]/', $clean)
                    || preg_match('#(?:^|/)(?:\.|\.\.|)(?:/|$)#', $clean)) {
                    $this->invalid('The ZIP contains an unsafe path.');
                }
                $key = strtolower($clean);
                if (isset($seen[$key])) {
                    $this->invalid('The package contains duplicate paths.');
                }
                $seen[$key] = true;
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                if ($opsys === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                    $this->invalid('Symbolic links are not accepted.');
                }
                $expanded += (int) ($entry['size'] ?? 0);
                if ($expanded > 250 * 1024 * 1024) {
                    $this->invalid('The expanded package exceeds the safe review limit.');
                }
                if (preg_match('#^(?:[^/]+/)?addon_info\.json$#', $name)) {
                    $manifests[] = $i;
                }
                $installer = $installer || (bool) preg_match('#^(?:[^/]+/)?installer(?:/|$)#', $name);
                $updater = $updater || (bool) preg_match('#^(?:[^/]+/)?updater(?:/|$)#', $name);
            }
            if (count($manifests) !== 1 || $installer === $updater) {
                $this->invalid('A legacy package needs one addon_info.json and either an installer or updater folder.');
            }
            $manifestIndex = $manifests[0];
            $size = (int) $zip->statIndex($manifestIndex)['size'];
            if ($size > 65536) {
                $this->invalid('The addon manifest is too large.');
            }
            $json = $zip->getFromIndex($manifestIndex, 65536);
            $metadata = is_string($json) ? json_decode($json, true) : null;
            if (! is_array($metadata) || ! is_scalar($metadata['product_id'] ?? null) || ! is_string($metadata['name'] ?? null)
                || trim($metadata['name']) === '' || mb_strlen($metadata['name']) > 200
                || ! is_scalar($metadata['version'] ?? null)) {
                $this->invalid('The addon manifest is incomplete.');
            }
            $product = DB::table('addons')->where('product_id', (string) $metadata['product_id'])->first(['name', 'current_version']);

            return response()->json([
                'name' => $metadata['name'],
                'version' => mb_substr((string) $metadata['version'], 0, 80),
                'type' => $installer ? 'Installer' : 'Updater',
                'known_product' => $product !== null,
                'legacy_version' => $product?->current_version,
                'entries' => $zip->numFiles,
                'expanded_bytes' => $expanded,
                'sha256' => hash_file('sha256', $upload->getRealPath()),
                'compatible' => false,
                'message' => 'Legacy package inspected without extracting or executing it. Port and review the package for Laravel and Next.js before deployment.',
            ]);
        } finally {
            $zip->close();
        }
    }
}
