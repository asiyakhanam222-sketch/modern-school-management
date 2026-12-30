<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LanguageSettingController extends Controller
{
    public function __construct(
        private AcademicContext $context,
        private AcademicReference $references,
    ) {}

    private function can(string $action): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('languages.'.$action);
    }

    private function authorizeAction(string $action): void
    {
        abort_unless($this->can('view') && $this->can($action), 403);
    }

    private function school(bool $lock = false): ?object
    {
        $query = DB::table('sch_settings')->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->first(['id', 'lang_id', 'languages']);
    }

    private function enabled(?object $school): array
    {
        $decoded = json_decode($school?->languages ?? '[]', true);

        return array_values(array_unique(array_filter(array_map('intval', is_array($decoded) ? $decoded : []), fn ($id) => $id > 0)));
    }

    private function assigned(): array
    {
        return DB::table('staff')->whereNotNull('lang_id')->distinct()->pluck('lang_id')
            ->merge(DB::table('portal_users')->whereNotNull('lang_id')->distinct()->pluck('lang_id'))
            ->map(fn ($id) => (int) $id)->unique()->all();
    }

    private function saveEnabled(object $school, array $enabled): void
    {
        $json = json_encode(array_values(array_unique($enabled)), JSON_THROW_ON_ERROR);
        if (strlen($json) > 500) {
            throw ValidationException::withMessages(['enabled' => 'The legacy enabled-language list has reached its storage limit.']);
        }
        DB::table('sch_settings')->where('id', $school->id)->update(['languages' => $json]);
    }

    private function resolveLanguage(Request $request): object
    {
        $id = $this->references->resolve('language', $request->input('language_ref'));

        return DB::table('languages')->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    public function index(): JsonResponse
    {
        $this->authorizeAction('view');
        $school = $this->school();
        $enabled = $this->enabled($school);
        $assigned = $this->assigned();

        return response()->json([
            'configured' => $school !== null,
            'can_add' => $this->can('add'),
            'can_edit' => $this->can('edit'),
            'can_delete' => $this->can('delete'),
            'languages' => DB::table('languages')->orderBy('language')->get()->map(function ($row) use ($school, $enabled, $assigned) {
                $id = (int) $row->id;
                $default = $school !== null && (int) $school->lang_id === $id;

                return [
                    'ref' => $this->references->make('language', $id),
                    'name' => $row->language,
                    'short_code' => $row->short_code,
                    'country_code' => trim($row->country_code),
                    'enabled' => in_array($id, $enabled, true),
                    'default' => $default,
                    'rtl' => (bool) $row->is_rtl,
                    'built_in' => $row->is_deleted !== 'yes',
                    'assigned' => in_array($id, $assigned, true),
                ];
            }),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAction('add');
        $data = $request->validate([
            'confirmed' => 'required|accepted',
            'name' => ['required', 'string', 'max:50', 'regex:/^[\pL\pM\pN][\pL\pM\pN ._()\-]*$/u'],
            'short_code' => ['required', 'string', 'max:35', 'regex:/^[a-zA-Z]{2,8}(-[a-zA-Z0-9]{2,8})*$/D'],
            'country_code' => ['required', 'string', 'regex:/^[a-zA-Z]{2}$/D'],
        ]);

        return response()->json(DB::transaction(function () use ($data) {
            abort_unless($this->school(true), 409, 'Configure General Settings first.');
            if (DB::table('languages')->whereRaw('LOWER(language) = ?', [mb_strtolower($data['name'])])->exists()) {
                throw ValidationException::withMessages(['name' => 'This language already exists.']);
            }
            $id = DB::table('languages')->insertGetId([
                'language' => $data['name'],
                'short_code' => strtolower($data['short_code']),
                'country_code' => strtolower($data['country_code']),
                'is_rtl' => 0,
                'is_deleted' => 'yes',
                'is_active' => 'no',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['message' => 'Language added successfully.', 'ref' => $this->references->make('language', $id)];
        }));
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeAction('edit');
        $data = $request->validate([
            'confirmed' => 'required|accepted',
            'language_ref' => 'required|string|max:250',
            'operation' => 'required|in:country,enabled,default,rtl',
            'country_code' => ['required_if:operation,country', 'string', 'regex:/^[a-zA-Z]{2}$/D'],
            'enabled' => 'required_if:operation,enabled|boolean',
            'rtl' => 'required_if:operation,rtl|boolean',
        ]);
        DB::transaction(function () use ($request, $data) {
            $school = $this->school(true);
            abort_unless($school, 409, 'Configure General Settings first.');
            $row = $this->resolveLanguage($request);
            $id = (int) $row->id;
            $enabled = $this->enabled($school);
            switch ($data['operation']) {
                case 'country':
                    DB::table('languages')->where('id', $id)->update(['country_code' => strtolower($data['country_code']), 'updated_at' => now()]);
                    break;
                case 'rtl':
                    DB::table('languages')->where('id', $id)->update(['is_rtl' => (int) $data['rtl'], 'updated_at' => now()]);
                    if ((int) $school->lang_id === $id) {
                        DB::table('sch_settings')->where('id', $school->id)->update(['is_rtl' => $data['rtl'] ? 'enabled' : 'disabled']);
                    }
                    break;
                case 'enabled':
                    abort_if(! $data['enabled'] && ((int) $school->lang_id === $id || in_array($id, $this->assigned(), true)), 409, 'The default or an assigned language cannot be disabled.');
                    $this->saveEnabled($school, $data['enabled'] ? array_merge($enabled, [$id]) : array_diff($enabled, [$id]));
                    break;
                case 'default':
                    abort_unless(in_array($id, $enabled, true), 422, 'Enable this language first.');
                    DB::table('sch_settings')->where('id', $school->id)->update(['lang_id' => $id, 'is_rtl' => $row->is_rtl ? 'enabled' : 'disabled']);
                    break;
            }
        });

        return response()->json(['message' => 'Language settings updated successfully.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->authorizeAction('delete');
        $request->validate(['confirmed' => 'required|accepted', 'language_ref' => 'required|string|max:250']);
        DB::transaction(function () use ($request) {
            $school = $this->school(true);
            abort_unless($school, 409, 'Configure General Settings first.');
            $row = $this->resolveLanguage($request);
            $id = (int) $row->id;
            abort_if($row->is_deleted !== 'yes' || (int) $school->lang_id === $id || in_array($id, $this->assigned(), true), 409, 'Built-in, default or assigned languages cannot be deleted.');
            $this->saveEnabled($school, array_diff($this->enabled($school), [$id]));
            DB::table('languages')->where('id', $id)->delete();
        });

        return response()->json(['message' => 'Language removed successfully.']);
    }
}
