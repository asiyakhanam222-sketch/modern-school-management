<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DatabaseBackupController extends Controller
{
    public function __construct(private DatabaseBackup $backup) {}

    private function allow(Request $request, string $permission): void
    {
        $school = $request->attributes->get('school');
        abort_unless($school['portal'] === 'staff' && in_array('*', $school['permissions'], true), 403);
        // Full SQL copies include sensitive school data, authentication hashes and
        // provider settings; unlike ordinary reports they are Super Admin only.
    }

    private function audit(Request $request, string $action, string $record): void
    {
        DB::table('logs')->insert([
            'action' => $action, 'message' => 'System Settings / Database Backup',
            'record_id' => $record, 'user_id' => $request->user()->staff_id, 'ip_address' => $request->ip(),
            'created_at' => today(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->allow($request, 'backup.view');

        return response()->json([
            'backups' => $this->backup->entries(),
            'can_create' => $this->backup->available(),
            'scheduled' => (bool) config('school-backup.scheduled'),
            'cron_configured' => DB::table('sch_settings')->count() === 1,
            'has_cron_key' => DB::table('sch_settings')->whereNotNull('cron_secret_key')->where('cron_secret_key', '<>', '')->exists(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, 'backup.add');
        $request->validate(['confirmed' => 'accepted']);
        $name = $this->backup->create();
        $this->audit($request, 'Insert', $name);

        return response()->json(['message' => 'Database backup created successfully.']);
    }

    public function upload(Request $request): JsonResponse
    {
        $this->allow($request, 'restore.view');
        $request->validate(['confirmed' => 'accepted', 'file' => 'required|file|max:102400|extensions:sql']);
        $name = $this->backup->upload($request->file('file')->getRealPath());
        $this->audit($request, 'Insert', $name);

        return response()->json(['message' => 'Backup uploaded privately. No database changes were made.']);
    }

    public function verify(Request $request): JsonResponse
    {
        $this->allow($request, 'restore.view');
        $name = $request->validate(['name' => 'required|string|max:100'])['name'];
        $trusted = $this->backup->trusted($this->backup->file($name));

        return response()->json(['trusted' => $trusted, 'name' => $name, 'command' => $trusted ? 'php artisan school:backup-restore '.$name.' --target=YOUR_ISOLATED_DATABASE' : null]);
    }

    public function download(Request $request)
    {
        $this->allow($request, 'backup.view');
        $name = $request->validate(['name' => 'required|string|max:100'])['name'];
        $path = $this->backup->file($name);
        $this->audit($request, 'Download', $name);

        return response()->download($path, $name, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->allow($request, 'backup.delete');
        $name = $request->validate(['name' => 'required|string|max:100', 'confirmed' => 'accepted'])['name'];
        $this->backup->remove($name);
        $this->audit($request, 'Archive', $name);

        return response()->json(['message' => 'Backup moved to the private recovery archive.']);
    }

    public function cronKey(Request $request): JsonResponse
    {
        $this->allow($request, 'restore.view');
        abort_unless(DB::table('sch_settings')->count() === 1, 409, 'Configure General Settings first.');

        return response()->json(['key' => DB::table('sch_settings')->value('cron_secret_key')]);
    }

    public function rotateCronKey(Request $request): JsonResponse
    {
        $this->allow($request, 'restore.view');
        $request->validate(['confirmed' => 'accepted']);
        DB::transaction(function () use ($request) {
            $school = DB::table('sch_settings')->lockForUpdate()->get(['id']);
            abort_unless($school->count() === 1, 409, 'Configure General Settings first.');
            DB::table('sch_settings')->where('id', $school->first()->id)->update(['cron_secret_key' => bin2hex(random_bytes(32))]);
            $this->audit($request, 'Update', 'cron-key');
        });

        return response()->json(['message' => 'Legacy cron key regenerated. Update any existing integrations.']);
    }
}
