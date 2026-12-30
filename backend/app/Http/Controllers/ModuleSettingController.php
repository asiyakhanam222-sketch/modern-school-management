<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ModuleSettingController extends Controller
{
    public function __construct(private AcademicContext $context) {}

    private function authorizeSettings(): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('superadmin.view'), 403);
    }

    public function index(): JsonResponse
    {
        $this->authorizeSettings();
        $staff = DB::table('permission_group')->where('system', 0)->orderBy('name')
            ->get(['name', 'short_code', 'is_active'])
            ->map(fn ($row) => [
                'name' => $row->name,
                'code' => $row->short_code,
                'enabled' => (bool) $row->is_active,
            ]);
        $portals = DB::table('permission_student as p')
            ->leftJoin('permission_group as g', 'p.group_id', '=', 'g.id')
            ->where('p.system', 0)->orderBy('p.name')
            ->get(['p.name', 'p.short_code', 'p.student', 'p.parent', 'p.group_id', 'g.is_active']);
        $result = ['staff' => $staff];
        foreach (['student', 'parent'] as $portal) {
            $result[$portal] = $portals->map(fn ($row) => [
                'name' => $row->name,
                'code' => $row->short_code,
                'enabled' => (bool) $row->{$portal},
                'module_enabled' => $row->group_id === null || (bool) $row->is_active,
            ]);
        }

        return response()->json($result);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'portal' => 'required|in:staff,student,parent',
            'code' => 'required|string|max:100',
            'enabled' => 'required|boolean',
            'confirmed' => 'required|accepted',
        ]);
        $enabled = (int) $data['enabled'];
        DB::transaction(function () use ($data, $enabled) {
            if ($data['portal'] === 'staff') {
                $row = DB::table('permission_group')->where('short_code', $data['code'])
                    ->where('system', 0)->lockForUpdate()->first();
                abort_unless($row, 404);
                if ((int) $row->is_active === $enabled) {
                    return;
                }
                DB::table('permission_group')->where('id', $row->id)->update(['is_active' => $enabled]);
                // Legacy module switches propagate to linked student and parent permissions.
                DB::table('permission_student')->where('group_id', $row->id)
                    ->update(['student' => $enabled, 'parent' => $enabled]);
                $this->audit($row, $data);

                return;
            }
            $row = DB::table('permission_student')->where('short_code', $data['code'])
                ->where('system', 0)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($enabled && $row->group_id !== null
                && ! DB::table('permission_group')->where('id', $row->group_id)->where('is_active', 1)->exists()) {
                throw ValidationException::withMessages(['enabled' => 'Enable the main module first.']);
            }
            DB::table('permission_student')->where('id', $row->id)
                ->update([$data['portal'] => $enabled]);
            $this->audit($row, $data);
        });

        return response()->json(['message' => 'Module access updated successfully.']);
    }

    private function audit(object $row, array $data): void
    {
        DB::table('logs')->insert([
            'action' => 'Update',
            'message' => 'System Settings / Modules / '.$data['portal'].' / '.$row->name.': '.($data['enabled'] ? 'enabled' : 'disabled'),
            'record_id' => (string) $row->id,
            'user_id' => request()->user()->staff_id,
            'ip_address' => request()->ip(),
            'created_at' => today(),
        ]);
    }
}
