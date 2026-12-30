<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FileTypeSettingController extends Controller
{
    private const FIELDS = ['file_extension', 'file_mime', 'file_size', 'image_extension', 'image_mime', 'image_size'];

    public function __construct(private AcademicContext $context) {}

    private function authorizeSettings(): void
    {
        $user = $this->context->policy->user();
        abort_unless($user['portal'] === 'staff' && in_array('*', $user['permissions'], true), 403);
    }

    public function index(): JsonResponse
    {
        $this->authorizeSettings();
        $row = DB::table('filetypes')->orderBy('id')->first(self::FIELDS);

        return response()->json(['configured' => $row !== null, 'settings' => $row ?? [
            'file_extension' => 'pdf, doc, docx, xls, xlsx, txt, csv, jpg, jpeg, png, webp',
            'file_mime' => 'application/pdf, application/msword, application/vnd.openxmlformats-officedocument.wordprocessingml.document, application/vnd.ms-excel, application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, text/plain, text/csv, image/jpeg, image/png, image/webp',
            'file_size' => 20971520,
            'image_extension' => 'jpg, jpeg, png, webp',
            'image_mime' => 'image/jpeg, image/png, image/webp',
            'image_size' => 5242880,
        ]]);
    }

    private function listValues(string $value, string $field, bool $mime): string
    {
        $items = array_unique(array_map(fn ($item) => strtolower(trim($item)), explode(',', $value)));
        $pattern = $mime ? '#^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$#D' : '/^[a-z0-9]{1,16}$/D';
        foreach ($items as $item) {
            if (! preg_match($pattern, $item)) {
                throw ValidationException::withMessages([$field => 'Enter comma-separated valid '.($mime ? 'MIME types.' : 'extensions without dots.')]);
            }
            if (! $mime && in_array($item, ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'exe', 'com', 'bat', 'cmd', 'ps1', 'sh', 'js', 'html', 'htm', 'svg', 'vbs', 'msi', 'dll'], true)) {
                throw ValidationException::withMessages([$field => 'Executable and active-content file types are not permitted.']);
            }
            if ($mime && str_starts_with($field, 'image_') && ! str_starts_with($item, 'image/')) {
                throw ValidationException::withMessages([$field => 'Image MIME types must start with image/.']);
            }
        }

        return implode(', ', $items);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'file_extension' => 'required|string|max:2000',
            'file_mime' => 'required|string|max:10000',
            'file_size' => 'required|integer|min:1|max:2147483647',
            'image_extension' => 'required|string|max:2000',
            'image_mime' => 'required|string|max:10000',
            'image_size' => 'required|integer|min:1|max:2147483647',
            'confirmed' => 'required|accepted',
        ]);
        unset($data['confirmed']);
        foreach (['file', 'image'] as $kind) {
            $data[$kind.'_extension'] = $this->listValues($data[$kind.'_extension'], $kind.'_extension', false);
            $data[$kind.'_mime'] = $this->listValues($data[$kind.'_mime'], $kind.'_mime', true);
        }
        DB::transaction(function () use ($data) {
            $this->context->lock();
            $row = DB::table('filetypes')->orderBy('id')->lockForUpdate()->first();
            if ($row) {
                DB::table('filetypes')->where('id', $row->id)->update($data);
                $id = $row->id;
            } else {
                $id = DB::table('filetypes')->insertGetId($data);
            }
            DB::table('logs')->insert([
                'action' => 'Update',
                'message' => 'System Settings / File Types',
                'record_id' => (string) $id,
                'user_id' => request()->user()->staff_id,
                'ip_address' => request()->ip(),
                'created_at' => today(),
            ]);
        });

        return response()->json(['message' => 'File type settings saved successfully.']);
    }
}
