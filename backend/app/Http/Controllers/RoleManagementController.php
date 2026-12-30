<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\SchoolAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoleManagementController extends Controller
{
    private const ACTIONS = ['view', 'add', 'edit', 'delete'];

    public function __construct(private AcademicContext $context, private AcademicReference $references) {}

    private function authorizeSuperAdmin(Request $request): void
    {
        $school = app(SchoolAccess::class)->context($request->user());
        abort_unless($school && $school['portal'] === 'staff' && in_array('*', $school['permissions'], true), 403);
    }

    private function role(string $reference): object
    {
        return DB::table('roles')->where('id', $this->references->resolve('school-role', $reference))->firstOrFail();
    }

    private function protectedRole(object $role): bool
    {
        return (int) $role->id === SchoolAccess::SUPER_ADMIN_ID || (bool) $role->is_superadmin;
    }

    private function roleRow(object $role, int $staffCount): array
    {
        $protected = $this->protectedRole($role);

        return [
            'ref' => $this->references->make('school-role', $role->id),
            'name' => $role->name,
            'system' => (bool) $role->is_system,
            'super_admin' => $protected,
            'staff_count' => $staffCount,
            'can_edit' => ! $protected && ! $role->is_system,
            'can_delete' => ! $protected && ! $role->is_system && $staffCount === 0,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->indexData($request));
    }

    private function indexData(Request $request): array
    {
        $this->authorizeSuperAdmin($request);
        $counts = DB::table('staff_roles')->selectRaw('role_id, count(*) as total')->groupBy('role_id')->pluck('total', 'role_id');

        return ['roles' => DB::table('roles')->orderBy('id')->get()->map(fn ($role) => $this->roleRow($role, (int) $counts->get($role->id, 0)))];
    }

    public function export(Request $request, string $format)
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate(['search' => 'nullable|string|max:100']);
        $search = mb_strtolower(trim($data['search'] ?? ''));
        $rows = collect($this->indexData($request)['roles'])
            ->filter(fn ($role) => str_contains(mb_strtolower($role['name']), $search))
            ->map(fn ($role) => [
                'Name' => $role['name'],
                'Type' => $role['super_admin'] ? 'Super Admin' : ($role['system'] ? 'System' : 'Custom'),
                'Staff' => $role['staff_count'],
            ])->values();

        return app(ReportExport::class)->download('roles', $format, ['rows' => $rows], []);
    }

    private function categories()
    {
        return DB::table('permission_category as c')
            ->leftJoin('permission_group as g', 'c.perm_group_id', '=', 'g.id')
            ->orderBy('g.id')->orderBy('c.id')
            ->get(['c.*', 'g.name as group_name', 'g.is_active as group_active']);
    }

    private function grants(object $role)
    {
        return DB::table('roles_permissions')->where('role_id', $role->id)->orderBy('id')->get();
    }

    private function revision(object $role, $grants, $categories): string
    {
        return hash_hmac('sha256', json_encode([$role, $grants, $categories], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function canChange(object $category, string $action): bool
    {
        return (bool) $category->group_active && trim((string) $category->short_code) !== '' &&
            trim((string) $category->short_code) !== 'superadmin' && (bool) $category->{'enable_'.$action};
    }

    public function detail(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $role = $this->role($request->validate(['role_ref' => 'required|string|max:250'])['role_ref']);
        $categories = $this->categories();
        $grants = $this->grants($role);
        $categoryById = $categories->keyBy('id');
        $effective = $grants->filter(fn ($grant) => (bool) $categoryById->get($grant->perm_cat_id)?->group_active)
            ->unique(fn ($grant) => $categoryById->get($grant->perm_cat_id)?->short_code)
            ->keyBy(fn ($grant) => $categoryById->get($grant->perm_cat_id)?->short_code);
        $byCategory = $grants->keyBy('perm_cat_id');

        return response()->json([
            'role' => $this->roleRow($role, DB::table('staff_roles')->where('role_id', $role->id)->count()),
            'revision' => $this->revision($role, $grants, $categories),
            'categories' => $categories->map(function ($category) use ($role, $effective, $byCategory) {
                $grant = $category->group_active ? $effective->get($category->short_code) : $byCategory->get($category->id);
                $actions = [];
                foreach (self::ACTIONS as $action) {
                    $actions[$action] = [
                        'allowed' => (bool) $category->{'enable_'.$action},
                        'editable' => ! $this->protectedRole($role) && $this->canChange($category, $action),
                        'granted' => $this->protectedRole($role) && (bool) $category->{'enable_'.$action} || (bool) ($grant?->{'can_'.$action}),
                    ];
                }

                return [
                    'ref' => $this->references->make('role-permission-category', $category->id),
                    'name' => $category->name,
                    'alias' => hash_hmac('sha256', (string) $category->short_code, (string) config('app.key')),
                    'group' => $category->group_name ?? 'Other',
                    'active' => (bool) $category->group_active,
                    'actions' => $actions,
                ];
            }),
        ]);
    }

    private function audit(Request $request, string $action, object $role): void
    {
        DB::table('logs')->insert([
            'action' => $action, 'message' => 'System Settings / Roles Permissions: '.$role->name,
            'record_id' => (string) $role->id, 'user_id' => $request->user()->staff_id,
            'ip_address' => $request->ip(), 'created_at' => today(),
        ]);
    }

    private function ensureName(string $name, ?int $except = null): void
    {
        $duplicate = DB::table('roles')->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))->exists();
        if ($duplicate || $name === '' || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw ValidationException::withMessages(['name' => 'Enter a unique, valid role name.']);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate(['name' => 'required|string|max:100', 'confirmed' => 'accepted']);

        return response()->json(DB::transaction(function () use ($request, $data) {
            $this->context->lock();
            $this->authorizeSuperAdmin($request);
            $name = trim($data['name']);
            $this->ensureName($name);
            $id = DB::table('roles')->insertGetId(['name' => $name, 'is_active' => 0, 'is_system' => 0, 'is_superadmin' => 0]);
            $role = DB::table('roles')->where('id', $id)->firstOrFail();
            $this->audit($request, 'Insert', $role);

            return ['message' => 'Role added successfully.'];
        }));
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate(['role_ref' => 'required|string|max:250', 'name' => 'required|string|max:100', 'confirmed' => 'accepted']);

        return response()->json(DB::transaction(function () use ($request, $data) {
            $this->context->lock();
            $this->authorizeSuperAdmin($request);
            $role = $this->role($data['role_ref']);
            abort_if($this->protectedRole($role) || $role->is_system, 403, 'System role names are protected.');
            $name = trim($data['name']);
            $this->ensureName($name, $role->id);
            DB::table('roles')->where('id', $role->id)->update(['name' => $name, 'updated_at' => now()]);
            $this->audit($request, 'Update', $role);

            return ['message' => 'Role updated successfully.'];
        }));
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate(['role_ref' => 'required|string|max:250', 'confirmed' => 'accepted']);

        return response()->json(DB::transaction(function () use ($request, $data) {
            $this->context->lock();
            $this->authorizeSuperAdmin($request);
            $role = $this->role($data['role_ref']);
            abort_if($this->protectedRole($role) || $role->is_system, 403, 'System roles cannot be deleted.');
            foreach (['staff_roles', 'events', 'notification_roles', 'staff_attendence_schedules'] as $table) {
                abort_if(DB::table($table)->where('role_id', $role->id)->exists(), 409, 'This role is already in use and cannot be deleted.');
            }
            foreach (['content_for', 'staff_rating'] as $table) {
                abort_if(DB::table($table)->whereIn('role', [$role->name, (string) $role->id])->exists(), 409, 'This role is already in use and cannot be deleted.');
            }
            DB::table('roles_permissions')->where('role_id', $role->id)->delete();
            DB::table('roles')->where('id', $role->id)->delete();
            $this->audit($request, 'Delete', $role);

            return ['message' => 'Role deleted successfully.'];
        }));
    }

    public function updateGrants(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate([
            'role_ref' => 'required|string|max:250', 'revision' => 'required|string|size:64', 'confirmed' => 'accepted',
            'changes' => 'required|array|min:1|max:1000', 'changes.*.category_ref' => 'required|string|max:250',
            'changes.*.action' => 'required|in:view,add,edit,delete', 'changes.*.granted' => 'required|boolean',
        ]);

        return response()->json(DB::transaction(function () use ($request, $data) {
            $this->context->lock();
            $this->authorizeSuperAdmin($request);
            $role = $this->role($data['role_ref']);
            abort_if($this->protectedRole($role), 403, 'Super Admin permissions cannot be changed.');
            $categories = $this->categories();
            $grants = $this->grants($role);
            abort_unless(hash_equals($this->revision($role, $grants, $categories), $data['revision']), 409, 'Permissions changed elsewhere. Reload before saving.');
            $byId = $categories->keyBy('id');
            $seen = [];
            foreach ($data['changes'] as $change) {
                $category = $byId->get($this->references->resolve('role-permission-category', $change['category_ref']));
                $action = $change['action'];
                abort_unless($category && $this->canChange($category, $action), 422, 'This action is not available for the permission.');
                $key = $category->short_code.':'.$action;
                if (isset($seen[$key])) {
                    abort_unless($seen[$key] === (bool) $change['granted'], 422, 'Conflicting permission changes.');

                    continue;
                }
                $seen[$key] = (bool) $change['granted'];
                $aliases = $categories->filter(fn ($candidate) => $candidate->group_active && $candidate->short_code === $category->short_code);
                $ids = $aliases->pluck('id');
                $matching = DB::table('roles_permissions')->where('role_id', $role->id)->whereIn('perm_cat_id', $ids);
                if ($matching->exists()) {
                    $matching->update(['can_'.$action => (int) $change['granted'], 'updated_at' => now()]);
                } elseif ($change['granted']) {
                    $initial = array_fill_keys(array_map(fn ($name) => 'can_'.$name, self::ACTIONS), 0);
                    $initial['can_'.$action] = 1;
                    DB::table('roles_permissions')->insert($initial + ['role_id' => $role->id, 'perm_cat_id' => $category->id]);
                }
            }
            $this->audit($request, 'Update', $role);

            return ['message' => 'Permissions updated successfully.'];
        }));
    }
}
