<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicContext;
use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\SchoolAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserStatusController extends Controller
{
    public function __construct(
        private AcademicContext $context,
        private AcademicReference $references,
    ) {}

    private function canView(): bool
    {
        return $this->context->policy->user()['portal'] === 'staff'
            && $this->context->policy->has('user_status.view');
    }

    private function canEdit(): bool
    {
        return $this->canView() && $this->context->policy->has('user_status.edit');
    }

    private function parentVisible(): bool
    {
        $value = DB::table('sch_settings')->orderBy('id')->value('guardian_name');

        return $value === null || (bool) $value;
    }

    private function filter(Request $request): array
    {
        abort_unless($this->canView(), 403);
        $data = $request->validate([
            'group' => 'nullable|in:student,parent,staff',
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1|max:100000',
            'status' => 'nullable|in:active,inactive',
        ]);
        $data['group'] = $data['group'] ?? 'student';
        abort_if($data['group'] === 'parent' && ! $this->parentVisible(), 403);

        return $data;
    }

    private function accounts(array $filter): Builder
    {
        $group = $filter['group'];
        $search = trim($filter['search'] ?? '');

        if ($group === 'staff') {
            $roleAssignment = DB::table('staff_roles')->selectRaw('staff_id, MIN(id) AS assignment_id')->groupBy('staff_id');
            $query = DB::table('staff as s')
                ->joinSub($roleAssignment, 'a', 'a.staff_id', '=', 's.id')
                ->join('staff_roles as sr', 'sr.id', '=', 'a.assignment_id')
                ->join('roles as r', 'r.id', '=', 'sr.role_id')
                ->leftJoin('staff_designation as d', 'd.id', '=', 's.designation')
                ->leftJoin('department as dep', 'dep.id', '=', 's.department')
                ->leftJoin('users as u', 'u.staff_id', '=', 's.id')
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')->from('staff_roles as protected_role')
                        ->join('roles as pr', 'pr.id', '=', 'protected_role.role_id')
                        ->whereColumn('protected_role.staff_id', 's.id')
                        ->where(fn ($where) => $where->where('pr.id', SchoolAccess::SUPER_ADMIN_ID)->orWhere('pr.is_superadmin', 1));
                })
                ->select(['s.id', 's.employee_id', 's.name', 's.surname', 's.email', 's.contact_no', 's.is_active', 'r.name as role', 'd.designation', 'dep.department_name', 'u.id as linked_id']);
            $fields = ['s.employee_id', 's.name', 's.surname', 's.email', 's.contact_no', 'r.name', 'd.designation', 'dep.department_name'];
            $statusField = 's.is_active';
            $activeValue = 1;
        } else {
            $session = $this->context->current();
            $enrollment = DB::table('student_session')->where('session_id', $session)
                ->selectRaw('student_id, MIN(id) AS enrollment_id')->groupBy('student_id');
            $query = DB::table('portal_users as p')->where('p.role', $group)
                ->leftJoin('users as u', 'u.portal_user_id', '=', 'p.id');
            if ($group === 'student') {
                $query->join('students as s', 's.id', '=', 'p.user_id')
                    ->joinSub($enrollment, 'e', 'e.student_id', '=', 's.id')
                    ->join('student_session as ss', 'ss.id', '=', 'e.enrollment_id')
                    ->leftJoin('classes as c', 'c.id', '=', 'ss.class_id')
                    ->leftJoin('sections as sec', 'sec.id', '=', 'ss.section_id')
                    ->where('s.is_active', 'yes')
                    ->select(['p.id', 'p.username', 'p.is_active', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.father_name', 's.mobileno', 'c.class', 'sec.section', 'u.id as linked_id']);
                $fields = ['p.username', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.father_name', 's.mobileno', 'c.class', 'sec.section'];
            } else {
                $guardians = DB::table('students as child')
                    ->joinSub($enrollment, 'e', 'e.student_id', '=', 'child.id')
                    ->whereNotNull('child.parent_id')
                    ->selectRaw('child.parent_id, MIN(child.id) AS child_id')->groupBy('child.parent_id');
                $query->joinSub($guardians, 'g', 'g.parent_id', '=', 'p.id')
                    ->join('students as s', 's.id', '=', 'g.child_id')
                    ->select(['p.id', 'p.username', 'p.is_active', 's.guardian_name', 's.guardian_phone', 'u.id as linked_id']);
                $fields = ['p.username', 's.guardian_name', 's.guardian_phone'];
            }
            $statusField = 'p.is_active';
            $activeValue = 'yes';
        }

        if ($search !== '') {
            $query->where(function ($q) use ($fields, $search) {
                foreach ($fields as $field) {
                    $q->orWhere($field, 'like', '%'.$search.'%');
                }
            });
        }

        if (isset($filter['status'])) {
            $query->where($statusField, $filter['status'] === 'active' ? '=' : '!=', $activeValue);
        }

        return $query->orderBy($group === 'staff' ? 's.id' : 'p.id');
    }

    private function row(object $account, string $group): array
    {
        $active = $group === 'staff' ? (bool) $account->is_active : $account->is_active === 'yes';
        $row = [
            'ref' => $this->references->make('user-status-'.$group, $account->id),
            'active' => $active,
            'linked' => $account->linked_id !== null,
            'can_change' => $this->canEdit() && ($group !== 'staff' || (int) $account->id !== (int) request()->user()->staff_id),
        ];
        $fields = match ($group) {
            'staff' => ['Employee ID' => $account->employee_id, 'Name' => trim($account->name.' '.$account->surname), 'Email' => $account->email, 'Role' => $account->role, 'Designation' => $account->designation, 'Department' => $account->department_name, 'Phone' => $account->contact_no],
            'parent' => ['Guardian name' => $account->guardian_name, 'Guardian phone' => $account->guardian_phone, 'Username' => $account->username],
            default => ['Admission no.' => $account->admission_no, 'Student name' => trim(implode(' ', array_filter([$account->firstname, $account->middlename, $account->lastname]))), 'Username' => $account->username, 'Class' => trim($account->class.' '.$account->section), 'Father name' => $account->father_name, 'Mobile number' => $account->mobileno],
        };
        $row['fields'] = array_map(fn ($value) => (string) $value, $fields);

        return $row;
    }

    public function index(Request $request): JsonResponse
    {
        $filter = $this->filter($request);
        $page = $this->accounts($filter)->paginate(25, ['*'], 'page', $filter['page'] ?? 1);

        return response()->json([
            'parent_visible' => $this->parentVisible(),
            'rows' => collect($page->items())->map(fn ($row) => $this->row($row, $filter['group'])),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function export(Request $request, string $format)
    {
        $filter = $this->filter($request);
        $accounts = $this->accounts($filter)->limit(5001)->get();
        abort_if($accounts->count() > 5000, 422, 'Narrow the search before exporting.');
        $rows = $accounts->map(function ($account) use ($filter) {
            $row = $this->row($account, $filter['group']);

            return $row['fields'] + ['Status' => $row['active'] ? 'Active' : 'Inactive', 'Login linked' => $row['linked'] ? 'Yes' : 'No'];
        })->all();

        return app(ReportExport::class)->download($filter['group'].'-users', $format, ['rows' => $rows], []);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($this->canEdit(), 403);
        $data = $request->validate([
            'confirmed' => 'required|accepted',
            'group' => 'required|in:student,parent,staff',
            'account_ref' => 'required|string|max:250',
            'active' => 'required|boolean',
        ]);
        $group = $data['group'];
        abort_if($group === 'parent' && ! $this->parentVisible(), 403);
        $id = $this->references->resolve('user-status-'.$group, $data['account_ref']);
        DB::transaction(function () use ($request, $data, $group, $id) {
            $this->context->lock();
            $key = $group === 'staff' ? 's.id' : 'p.id';
            $account = $this->accounts(['group' => $group])->where($key, $id)->firstOrFail();
            if ($group === 'staff') {
                abort_if((int) $request->user()->staff_id === $id, 403, 'You cannot change your own account status.');
                DB::table('staff')->where('id', $id)->update(['is_active' => (int) $data['active'], 'updated_at' => now()]);
            } else {
                DB::table('portal_users')->where('id', $id)->where('role', $group)->update(['is_active' => $data['active'] ? 'yes' : 'no', 'updated_at' => now()]);
            }
            if (! $data['active'] && $account->linked_id && config('session.driver') === 'database') {
                DB::table(config('session.table'))->where('user_id', $account->linked_id)->update(['payload' => '', 'last_activity' => 0]);
            }
        });

        return response()->json(['message' => $data['active'] ? 'Account enabled.' : 'Account disabled.']);
    }
}
