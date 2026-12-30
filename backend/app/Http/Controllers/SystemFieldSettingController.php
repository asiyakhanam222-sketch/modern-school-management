<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\SystemFieldPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SystemFieldSettingController extends Controller
{
    public function __construct(private AcademicContext $context) {}

    private function authorizeAccess(string $grant): void
    {
        abort_unless($this->context->policy->user()['portal'] === 'staff' && $this->context->policy->has($grant), 403);
    }

    public function index(): JsonResponse
    {
        $this->authorizeAccess('system_fields.view');
        $settings = DB::table('sch_settings')->orderBy('id')->first(array_keys(SystemFieldPolicy::STUDENT + SystemFieldPolicy::STAFF));
        $groups = [];
        foreach (['student' => SystemFieldPolicy::STUDENT, 'staff' => SystemFieldPolicy::STAFF] as $group => $fields) {
            foreach ($fields as $code => $names) {
                $groups[$group][] = [
                    'code' => $code,
                    'enabled' => ! isset($settings?->$code) || (int) $settings->$code !== 0,
                    'connected' => count($names) > 0,
                ];
            }
        }

        return response()->json(['groups' => $groups, 'can_edit' => $this->context->policy->has('system_fields.edit')]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeAccess('system_fields.edit');
        $fields = SystemFieldPolicy::STUDENT + SystemFieldPolicy::STAFF;
        $data = $request->validate([
            'code' => 'required|in:'.implode(',', array_keys($fields)),
            'enabled' => 'required|boolean',
            'confirmed' => 'required|accepted',
        ]);
        if (! $fields[$data['code']]) {
            throw ValidationException::withMessages(['code' => 'This setting requires additional workflow integration.']);
        }

        DB::transaction(function () use ($data) {
            $this->context->lock();
            $row = DB::table('sch_settings')->orderBy('id')->lockForUpdate()->firstOrFail(['id']);
            $code = $data['code'];
            DB::table('sch_settings')->where('id', $row->id)->update([$code => (int) $data['enabled']]);
            if (! $data['enabled'] && array_key_exists($code, SystemFieldPolicy::STUDENT)) {
                $names = $code === 'guardian_name' ? [$code, 'if_guardian_is'] : [$code];
                foreach (['student_edit_fields', 'online_admission_fields'] as $table) {
                    DB::table($table)->whereIn('name', $table === 'online_admission_fields' && $code === 'guardian_pic' ? ['guardian_pic', 'guardian_photo'] : $names)->update(['status' => 0]);
                }
            }
            $this->context->audit('update', 'System Fields / '.$code, $row->id);
        });

        return response()->json(['message' => 'System field setting saved.']);
    }
}
