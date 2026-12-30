<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\FeeLedger;
use App\Services\HumanResourceService;
use App\Services\ReportExport;
use App\Services\StudentCustomFields;
use App\Services\SystemFieldPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HumanResourceController extends Controller
{
    private const RELATED = ['staff', 'unlinked', 'departments', 'designations', 'roles', 'attendance-types', 'leave-types'];

    private const DOCS = ['image', 'resume', 'joining_letter', 'resignation_letter', 'other_document_file'];

    public function __construct(private HumanResourceService $service, private AcademicReference $refs) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('hr-'.($kind === 'unlinked' || $kind === 'disabled' ? 'staff' : $kind), $id);
    }

    private function resolve(string $kind, mixed $ref): int
    {
        return $this->refs->resolve('hr-'.($kind === 'unlinked' || $kind === 'disabled' ? 'staff' : $kind), $ref);
    }

    private function scope(string $key)
    {
        return $this->service->query('staff')->where('is_active', $key === 'disabled' ? 0 : 1)->whereNotIn('id', DB::table('staff_roles')->where('role_id', 7)->select('staff_id'));
    }

    private function label(string $key, object $row): string
    {
        return trim($row->name.' '.$row->surname.' ('.$row->employee_id.')');
    }

    private function grant(string $key): string
    {
        return match ($key) {
            'disabled' => 'disable_staff','ratings' => 'teachers_rating',default => $this->service->spec($key)[1]
        };
    }

    private function roles(): array
    {
        return DB::table('roles')->where('id', '!=', 7)->orderBy('name')->get(['id', 'name'])->mapWithKeys(fn ($r) => [$this->ref('roles', $r->id) => $r->name])->all();
    }

    private function additional(string $key): array
    {
        $s = $this->service;
        if ($key === 'disabled') {
            $s->register->authorize('disable_staff.view');
            $rows = $this->scope($key)->orderBy('name')->get(['id', 'employee_id', 'name', 'surname', 'email', 'contact_no', 'disable_at']);

            return ['fields' => ['employee_id' => ['Employee number', 'string'], 'name' => ['Name', 'string'], 'surname' => ['Surname', 'string'], 'email' => ['Email', 'string'], 'contact_no' => ['Phone', 'string'], 'disable_at' => ['Disabled on', 'date_format:Y-m-d']], 'choices' => [], 'rows' => $rows, 'actions' => ['restore']];
        }
        $s->register->authorize('teachers_rating.view');
        $rows = DB::table('staff_rating as r')->join('staff as s', 's.id', '=', 'r.staff_id')->where('s.is_active', 1)->whereNotIn('s.id', DB::table('staff_roles')->where('role_id', 7)->select('staff_id'))
            ->leftJoin('portal_users as u', 'u.id', '=', 'r.user_id')->leftJoin('students as st', 'st.id', '=', 'u.user_id')->get(['r.id', 'r.rate', 'r.status', 'r.comment', 'r.role', 'r.entrydt', 's.name', 's.surname', 's.employee_id', 'st.firstname', 'st.lastname', 'st.admission_no'])->map(function ($r) {
                return (object) ['id' => $r->id, 'teacher' => trim($r->name.' '.$r->surname.' ('.$r->employee_id.')'), 'student' => trim(($r->firstname ?? '').' '.($r->lastname ?? '').' '.($r->admission_no ?? '')), 'rate' => $r->rate, 'comment' => $r->comment, 'status' => $r->status ? 'Approved' : 'Pending', 'role' => $r->role, 'entrydt' => $r->entrydt];
            });

        return ['fields' => ['teacher' => ['Teacher', 'string'], 'student' => ['Student', 'string'], 'rate' => ['Rating', 'integer'], 'comment' => ['Comment', 'string'], 'status' => ['Status', 'string'], 'role' => ['Submitted by role', 'string'], 'entrydt' => ['Date', 'string']], 'choices' => [], 'rows' => $rows, 'actions' => array_values(array_filter(['edit', 'delete'], fn ($a) => $s->allow('teachers_rating.'.$a)))];
    }

    public function index(Request $r, string $key): JsonResponse
    {
        return response()->json($this->indexData($r, $key));
    }

    private function indexData(Request $r, string $key): array
    {
        $v = $r->validate(['q' => 'nullable|string|max:150', 'role' => 'nullable|string', 'date' => 'nullable|date_format:Y-m-d', 'month' => 'nullable|string', 'year' => 'nullable|integer|min:1900|max:2200', 'page' => 'nullable|integer|min:1|max:100000']);
        $s = $this->service;
        $data = in_array($key, ['disabled', 'ratings']) ? $this->additional($key) : $s->index($key);
        $fields = $data['fields'];
        $roleMap = DB::table('staff_roles')->where('is_active', 1)->pluck('role_id', 'staff_id');
        $roles = $this->roles();
        if ($key === 'payroll' && $s->allow('staff_payroll.delete')) {
            $data['actions'][] = 'reverse';
        }
        if ($key === 'staff') {
            $data['rows'] = $data['rows']->filter(fn ($r) => (int) $r->is_active === 1 && ($roleMap[$r->id] ?? 0) != 7)->values();
            if ($s->allow('disable_staff.view')) {
                $data['actions'][] = 'disable';
            }
        }
        $choices = [];
        foreach ($data['choices'] as $kind => $values) {
            foreach ($values as $id => $name) {
                $choices[$kind][in_array($kind, self::RELATED) ? $this->ref($kind, (int) $id) : $id] = $name;
            }
        }
        $rows = [];
        foreach ($data['rows'] as $original) {
            $old = (array) $original;
            $id = $old['id'];
            unset($old['id']);
            $staffId = in_array($key, ['staff', 'disabled']) ? $id : ($old['staff_id'] ?? null);
            if ($staffId && ($roleMap[$staffId] ?? 0) == 7 && ! $s->allow('*')) {
                continue;
            }
            $role = $staffId && isset($roleMap[$staffId]) ? $this->ref('roles', $roleMap[$staffId]) : null;
            if (! empty($v['role']) && $role !== $v['role']) {
                continue;
            }
            if (! empty($v['date']) && ($old['date'] ?? null) !== $v['date']) {
                continue;
            }
            if (! empty($v['month']) && ($old['month'] ?? null) !== $v['month']) {
                continue;
            }
            if (! empty($v['year']) && (int) ($old['year'] ?? 0) !== (int) $v['year']) {
                continue;
            }
            $row = ['ref' => $this->ref($key, $id), 'values' => [], 'extra' => (array) ($old['_extra'] ?? []), 'locked' => (bool) ($old['_locked'] ?? false), 'role' => $role ? $roles[$role] ?? '—' : '—'];
            if ($key === 'requests') {
                $row['locked'] = ($row['extra']['Status'] ?? '') !== 'pending';
            }
            foreach ($fields as $f => $spec) {
                $value = $old[$f] ?? null;
                if (isset($spec[2]) && in_array($spec[2], self::RELATED)) {
                    $value = $value ? $this->ref($spec[2], (int) $value) : null;
                }
                if (is_string($value) && str_contains($spec[1], 'date_format:H:i')) {
                    $value = substr($value, 0, 5);
                }$row['values'][$f] = $value;
            }
            if ($key === 'staff') {
                $row['role_ref'] = $role;
            }
            if ($key === 'payroll') {
                $row['locked'] = in_array($old['status'], ['paid', 'reversed']);
            }
            if (! empty($v['q'])) {
                $display = [];
                foreach ($fields as $k => $spec) {
                    $display[] = isset($spec[2]) ? ($choices[$spec[2]][$row['values'][$k]] ?? '') : $row['values'][$k];
                }
                if (! str_contains(mb_strtolower(implode(' ', $display)), mb_strtolower($v['q']))) {
                    continue;
                }
            }
            $rows[$id] = $row;
        }
        $total = count($rows);
        $last = max(1, (int) ceil($total / 25));
        $page = min($v['page'] ?? 1, $last);
        // Enrich only the visible page; each relation is fetched once, not once per row.
        $rows = array_slice($rows, ($page - 1) * 25, 25, true);
        $ids = array_keys($rows);
        $custom = [];
        if ($key === 'staff') {
            $defs = DB::table('custom_fields')->where('belong_to', 'staff')->where('is_active', 1)->orderBy('weight')->get(['id', 'name', 'type', 'validation', 'field_values', 'belong_to', 'bs_column', 'visible_on_table']);
            $saved = DB::table('custom_field_values')->whereIn('belong_table_id', $ids)->whereIn('custom_field_id', $defs->pluck('id'))->get(['belong_table_id', 'custom_field_id', 'field_value'])->groupBy('belong_table_id');
            $documents = DB::table('staff')->whereIn('id', $ids)->get(['id', ...self::DOCS])->keyBy('id');
            foreach ($defs as $c) {
                $custom[] = ['ref' => $this->ref('custom-field', $c->id), 'name' => $c->name, 'type' => $c->type, 'required' => (bool) $c->validation, 'column' => (int) ($c->bs_column ?: 12), 'visible' => (bool) $c->visible_on_table, 'choices' => array_values(array_filter(array_map('trim', explode(',', (string) $c->field_values)), fn ($option) => $option !== ''))];
            }
            foreach ($rows as $id => &$row) {
                $values = ($saved[$id] ?? collect())->pluck('field_value', 'custom_field_id');
                $row['custom'] = [];
                foreach ($defs as $c) {
                    $row['custom'][$this->ref('custom-field', $c->id)] = $values[$c->id] ?? '';
                }
                $doc = $documents[$id] ?? null;
                $row['documents'] = array_values(array_filter(self::DOCS, fn ($f) => str_starts_with((string) ($doc?->$f ?? ''), 'hr-private/')));
            }unset($row);
        } elseif ($key === 'attendance') {
            $flags = DB::table('staff_attendance')->whereIn('id', $ids)->get(['id', 'biometric_attendence', 'qrcode_attendance'])->keyBy('id');
            foreach ($rows as $id => &$row) {
                $a = $flags[$id] ?? null;
                $row['locked'] = (bool) ($a?->biometric_attendence || $a?->qrcode_attendance);
            }unset($row);
        } elseif ($key === 'payroll') {
            $components = DB::table('payslip_allowance')->whereIn('payslip_id', $ids)->get(['payslip_id', 'allowance_type', 'amount', 'cal_type'])->groupBy('payslip_id');
            foreach ($rows as $id => &$row) {
                $row['components'] = ($components[$id] ?? collect())->map(fn ($line) => ['allowance_type' => $line->allowance_type, 'amount' => $line->amount, 'cal_type' => $line->cal_type])->values();
            }unset($row);
        } elseif (in_array($key, ['requests', 'leave'])) {
            $documents = DB::table('staff_leave_request')->whereIn('id', $ids)->pluck('document_file', 'id');
            foreach ($rows as $id => &$row) {
                $row['documents'] = str_starts_with((string) ($documents[$id] ?? ''), 'hr-private/') ? ['document_file'] : [];
            }unset($row);
        }
        // Keep historical staff labels, but only offer eligible active staff in new leave forms.
        $eligibleStaffRefs = $key === 'leave'
            ? $this->scope('staff')->pluck('id')
                ->map(fn ($staffId) => $this->ref('staff', (int) $staffId))->values()->all()
            : null;
        $session = $s->register->context->current();

        return ['eligible_staff_refs' => $eligibleStaffRefs, 'hidden_fields' => $key === 'staff' ? app(SystemFieldPolicy::class)->hidden('staff') : [], 'custom_fields' => $custom, 'fields' => $fields, 'choices' => $choices, 'rows' => array_values($rows), 'actions' => $data['actions'], 'roles' => $roles, 'can_assign_role' => $s->allow('*'), 'session_ref' => $session ? $this->ref('session', $session) : null, 'total' => $total, 'page' => $page, 'last_page' => $last, 'today' => today()->toDateString(), 'currency' => $data['school']->currency ?? null];
    }

    public function change(Request $r, string $key): JsonResponse
    {
        $s = $this->service;
        $s->register->authorize($this->grant($key).'.view');
        $v = $r->validate(['confirmed' => 'accepted']);
        $ref = $r->query('ref');
        $id = $ref ? $this->resolve($key, $ref) : null;
        $delete = $r->isMethod('DELETE');
        abort_if(($delete || $r->isMethod('PATCH')) && ! $id, 404);

        return response()->json(DB::transaction(function () use ($r, $s, $key, $id, $delete) {
            $ctx = $s->register->context;
            $ctx->lock();
            $input = $r->all();
            if ($key === 'ratings') {
                $s->register->authorize('teachers_rating.'.($delete ? 'delete' : 'edit'));
                abort_unless($id, 404);
                DB::table('staff_rating')->where('id', $id)->whereIn('staff_id', $this->scope('staff')->select('id'))->firstOrFail();
                if ($delete) {
                    DB::table('staff_rating')->where('id', $id)->delete();
                } else {
                    DB::table('staff_rating')->where('id', $id)->update(['status' => 1]);
                }
            } elseif ($key === 'disabled' || ($key === 'staff' && $r->input('operation') === 'disable')) {
                $s->register->authorize('disable_staff.view');
                abort_unless($id && ! $delete, 404);
                $this->scope($key === 'disabled' ? 'disabled' : 'staff')->where('id', $id)->firstOrFail();
                $s->ensure($id != (int) $r->user()->staff_id, 'You cannot disable your own account.');
                $date = $key === 'disabled' ? null : $r->validate(['disable_at' => 'required|date_format:Y-m-d'])['disable_at'];
                DB::table('staff')->where('id', $id)->update(['is_active' => $key === 'disabled' ? 1 : 0, 'disable_at' => $date]);
            } elseif ($key === 'payroll' && $r->input('operation') === 'reverse') {
                $s->register->authorize('staff_payroll.delete');
                abort_unless($id && ! $delete, 404);
                $old = $s->query('payroll')->where('id', $id)->firstOrFail();
                $s->ensure($old->status === 'paid', 'Only a paid statement can be reversed.');
                $reason = $r->validate(['reason' => 'required|string|max:200'])['reason'];
                DB::table('logs')->insert(['action' => 'reverse', 'message' => 'Payroll reversal: '.$reason, 'record_id' => (string) $id, 'user_id' => $r->user()->staff_id, 'ip_address' => $r->ip(), 'created_at' => today()]);
                DB::table('staff_payslip')->where('id', $id)->update(['status' => 'reversed']);
            } else {
                $spec = $s->spec($key);
                if ($spec[3]) {
                    $input['_session'] = $this->resolve('session', $r->input('session_ref'));
                } elseif (isset($input['_session'])) {
                    abort(404);
                }
                if ($key === 'staff' && $id) {
                    $this->scope('staff')->where('id', $id)->firstOrFail();
                }
                foreach ($spec[2] as $f => $def) {
                    if (isset($def[2]) && in_array($def[2], self::RELATED) && isset($input[$f])) {
                        $input[$f] = $this->resolve($def[2], $input[$f]);
                    }
                }
                if ($key === 'leave' && ! $delete && ! $id && isset($input['staff_id'])) {
                    $s->ensure(
                        $this->scope('staff')->where('id', $input['staff_id'])->exists(),
                        'Select an eligible active employee for a leave request.'
                    );
                } elseif (in_array($key, ['attendance', 'payroll', 'allowances']) && ! $delete && ! $id && isset($input['staff_id'])) {
                    $this->scope('staff')->where('id', $input['staff_id'])->firstOrFail();
                }
                if ($key === 'staff' && ! $delete) {
                    $input['is_active'] = 1;
                }
                $components = null;
                if ($key === 'payroll' && ! $delete && $r->has('components')) {
                    $components = $r->validate(['components' => 'array|max:100', 'components.*.allowance_type' => 'required|string|max:200', 'components.*.amount' => 'required|numeric|decimal:0,2|min:0|max:99999999', 'components.*.cal_type' => 'required|in:positive,negative'])['components'];
                    $positive = 0;
                    $negative = 0;
                    foreach ($components as $line) {
                        $c = FeeLedger::cents($line['amount']);
                        if ($line['cal_type'] === 'positive') {
                            $positive += $c;
                        } else {
                            $negative += $c;
                        }
                    }
                    $r->validate(['leave_deduction' => 'required|integer|min:0|max:99999999']);
                    $input['total_allowance'] = FeeLedger::money($positive);
                    $input['total_deduction'] = FeeLedger::money($negative + 100 * (int) $r->input('leave_deduction'));
                    if ($id) {
                        $old = DB::table('staff_payslip')->where('id', $id)->firstOrFail();
                        $s->ensure((int) $old->staff_id === (int) $input['staff_id'] && $old->month === $input['month'] && (int) $old->year === (int) $input['year'], 'Preserve employee and period of an existing payslip.');
                    }
                }
                $result = $s->write($key, $input, $id, $delete);
                $id = $result['id'];
                if ($components !== null) {
                    DB::table('payslip_allowance')->where('payslip_id', $id)->delete();
                    foreach ($components as $line) {
                        DB::table('payslip_allowance')->insert($line + ['payslip_id' => $id, 'staff_id' => $input['staff_id']]);
                    }
                }
                if ($key === 'staff' && ! $delete) {
                    $defs = DB::table('custom_fields')->where('belong_to', 'staff')->where('is_active', 1)->get(['id', 'name', 'type', 'validation', 'field_values', 'belong_to', 'bs_column', 'visible_on_table']);
                    $posted = $r->input('custom', []);
                    abort_unless(is_array($posted), 422);
                    foreach ($defs as $definition) {
                        $fieldReference = $this->ref('custom-field', $definition->id);
                        $prior = DB::table('custom_field_values')->where('belong_table_id', $id)
                            ->where('custom_field_id', $definition->id)->value('field_value');
                        $input = $posted[$fieldReference] ?? $prior ?? '';
                        if (in_array($definition->type, ['radio', 'dropdown'], true)) {
                            $definition->type = 'select';
                        }
                        $candidate = $input;
                        if (in_array($definition->type, ['multiselect', 'checkbox'], true) && is_array($input)
                            && ! array_filter($input, fn ($value) => $value !== null && ! is_string($value))) {
                            $candidate = implode(',', array_filter(array_map(fn ($value) => trim((string) $value), $input), fn ($value) => $value !== ''));
                        }
                        $unchanged = $prior !== null && $candidate === (string) $prior
                            && (! $definition->validation || $candidate !== '');
                        $value = $unchanged ? $candidate : app(StudentCustomFields::class)->normalize($definition, $input);
                        DB::table('custom_field_values')->updateOrInsert(
                            ['belong_table_id' => $id, 'custom_field_id' => $definition->id],
                            ['field_value' => $value]
                        );
                    }
                }
                if ($key === 'staff' && ! $delete && $r->filled('role_ref')) {
                    abort_unless($s->allow('*'), 403);
                    $role = $this->resolve('roles', $r->input('role_ref'));
                    abort_unless(DB::table('roles')->where('id', $role)->where('is_superadmin', 0)->exists(), 422);
                    // Role changes of linked accounts are managed in the existing access workflow.
                    $linked = DB::table('users')->where('staff_id', $id)->exists();
                    $original = DB::table('staff_roles')->where('staff_id', $id)->value('role_id');
                    $s->ensure(! $linked || (int) $original === $role, 'Change linked-account roles through access management.');
                    if (! $linked) {
                        DB::table('staff_roles')->updateOrInsert(['staff_id' => $id], ['role_id' => $role, 'is_active' => 1]);
                    }
                }
                if (! $delete && in_array($key, ['staff', 'requests', 'leave'])) {
                    $docs = $key === 'staff' ? array_diff(self::DOCS, app(SystemFieldPolicy::class)->hidden('staff')) : ['document_file'];
                    foreach ($docs as $f) {
                        if ($r->hasFile($f)) {
                            $r->validate([$f => 'file|max:5120|mimes:pdf,jpg,jpeg,png,doc,docx']);
                            $path = $r->file($f)->store('hr-private/'.$key, 'local');
                            $table = $key === 'staff' ? 'staff' : 'staff_leave_request';
                            DB::table($table)->where('id', $id)->update([$f => $path]);
                        }
                    }
                }
            }
            $ctx->audit($delete ? 'delete' : 'update', 'human resource '.$key, $id);

            return ['ref' => $this->ref($key, $id), 'message' => $delete ? 'Record deleted' : 'Record saved'];
        }));
    }

    public function attachment(Request $r, string $key)
    {
        abort_unless(in_array($key, ['staff', 'requests', 'leave']), 404);
        $this->service->register->authorize($this->grant($key).'.view');
        $id = $this->resolve($key, $r->query('ref'));
        $kind = $r->query('kind');
        abort_unless(in_array($kind, $key === 'staff' ? self::DOCS : ['document_file']), 404);
        $row = $key === 'staff' ? $this->scope('staff')->where('id', $id)->firstOrFail() : $this->service->query($key)->where('id', $id)->firstOrFail();
        $path = $row->$kind;
        abort_unless(is_string($path) && preg_match('~^hr-private/(staff|requests|leave)/[a-zA-Z0-9]+\.[a-zA-Z0-9]+$~D', $path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $kind.'.'.pathinfo($path, PATHINFO_EXTENSION));
    }

    public function roster(Request $r): JsonResponse
    {
        $s = $this->service;
        $s->register->authorize('staff_attendance.view');
        $v = $r->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today', 'role' => 'nullable|string']);
        $role = empty($v['role']) ? null : $this->resolve('roles', $v['role']);
        $staff = $this->scope('staff')->when($role, fn ($q) => $q->whereIn('id', DB::table('staff_roles')->where('role_id', $role)->where('is_active', 1)->select('staff_id')))->orderBy('name')->get(['id', 'employee_id', 'name', 'surname']);
        $existing = DB::table('staff_attendance')->where('date', $v['date'])->whereIn('staff_id', $staff->pluck('id'))->get()->keyBy('staff_id');
        $types = [];
        foreach ($s->options('attendance-types') as $id => $label) {
            $types[$this->ref('attendance-types', $id)] = $label;
        }

        return response()->json(['types' => $types, 'rows' => $staff->map(function ($row) use ($existing) {
            $a = $existing[$row->id] ?? null;

            return ['ref' => $this->ref('staff', $row->id), 'name' => $this->label('staff', $row), 'status' => $a ? $this->ref('attendance-types', $a->staff_attendance_type_id) : '', 'in_time' => substr($a->in_time ?? '', 0, 5), 'out_time' => substr($a->out_time ?? '', 0, 5), 'remark' => $a->remark ?? '', 'locked' => (bool) (($a->biometric_attendence ?? 0) || ($a->qrcode_attendance ?? 0))];
        })->values()]);
    }

    public function saveRoster(Request $r): JsonResponse
    {
        $s = $this->service;
        $s->register->authorize('staff_attendance.view');
        $v = $r->validate(['confirmed' => 'accepted', 'date' => 'required|date_format:Y-m-d|before_or_equal:today', 'rows' => 'required|array|min:1|max:500', 'rows.*.ref' => 'required|string|distinct', 'rows.*.status' => 'required|string', 'rows.*.remark' => 'nullable|string|max:200', 'rows.*.in_time' => 'nullable|date_format:H:i', 'rows.*.out_time' => 'nullable|date_format:H:i']);

        return response()->json(DB::transaction(function () use ($s, $v) {
            $ctx = $s->register->context;
            $ctx->lock();
            foreach ($v['rows'] as $row) {
                $staff = $this->resolve('staff', $row['ref']);
                $this->scope('staff')->where('id', $staff)->firstOrFail();
                $type = $this->resolve('attendance-types', $row['status']);
                $old = DB::table('staff_attendance')->where('staff_id', $staff)->where('date', $v['date'])->first();
                $s->ensure(! $old || ! ($old->biometric_attendence || $old->qrcode_attendance), 'Device-recorded attendance is protected.');
                $s->write('attendance', ['staff_id' => $staff, 'date' => $v['date'], 'staff_attendance_type_id' => $type, 'remark' => $row['remark'] ?? '', 'in_time' => $row['in_time'] ?? null, 'out_time' => $row['out_time'] ?? null], $old?->id);
            }

            return ['message' => 'Attendance saved atomically', 'count' => count($v['rows'])];
        }));
    }

    private function profileStaff(Request $r): int
    {
        $this->service->register->authorize('staff.view');
        $staff = $this->resolve('staff', $r->query('ref'));
        $this->scope('staff')->where('id', $staff)->firstOrFail();

        return $staff;
    }

    public function history(Request $r): JsonResponse
    {
        $staff = $this->profileStaff($r);
        $s = $this->service;
        $year = $r->validate(['year' => 'nullable|integer|min:1900|max:2200'])['year'] ?? today()->year;
        $result = ['year' => (int) $year, 'sections' => [], 'timeline' => [], 'timeline_actions' => array_values(array_filter(['add', 'edit', 'delete'], fn ($a) => $s->allow('staff_timeline.'.$a) && $s->allow('staff_timeline.view')))];
        if ($s->allow('staff_attendance.view')) {
            $result['sections']['Attendance'] = DB::table('staff_attendance as a')->leftJoin('staff_attendance_type as t', 'a.staff_attendance_type_id', '=', 't.id')->where('a.staff_id', $staff)->whereBetween('a.date', ["$year-01-01", "$year-12-31"])->orderByDesc('a.date')->get(['a.date', 't.type as status', 'a.in_time', 'a.out_time', 'a.remark']);
        }
        if ($s->allow('staff_payroll.view')) {
            $result['sections']['Payroll'] = DB::table('staff_payslip')->where('staff_id', $staff)->where('year', $year)->orderByDesc('payment_date')->get(['month', 'year', 'basic', 'net_salary', 'status', 'payment_mode', 'payment_date']);
        }
        if ($s->allow('approve_leave_request.view') || ($staff === request()->user()->staff_id && $s->allow('apply_leave.view'))) {
            $result['sections']['Leave requests'] = $s->query('leave')->leftJoin('leave_types', 'staff_leave_request.leave_type_id', '=', 'leave_types.id')->where('staff_id', $staff)->get(['leave_types.type', 'leave_from', 'leave_to', 'leave_days', 'status', 'employee_remark', 'admin_remark']);
            $result['sections']['Leave allowances'] = $s->query('allowances')->leftJoin('leave_types', 'staff_leave_details.leave_type_id', '=', 'leave_types.id')->where('staff_id', $staff)->get(['leave_types.type', 'alloted_leave']);
        }
        $result['timeline'] = ! $s->allow('staff_timeline.view') ? [] : DB::table('staff_timeline')->where('staff_id', $staff)->when($staff === $r->user()->staff_id, fn ($q) => $q->where('status', 'yes'))->orderByDesc('timeline_date')->get(['id', 'title', 'timeline_date', 'description', 'status', 'document'])->map(fn ($t) => ['ref' => $this->ref('timeline', $t->id), 'title' => $t->title, 'date' => $t->timeline_date, 'description' => $t->description, 'status' => $t->status, 'document' => str_starts_with((string) $t->document, 'hr-private/timeline/')]);

        return response()->json($result);
    }

    public function timeline(Request $r): JsonResponse
    {
        $staff = $this->profileStaff($r);
        $s = $this->service;
        $s->register->authorize('staff_timeline.view');
        $s->register->authorize('staff_timeline.'.($r->isMethod('DELETE') ? 'delete' : ($r->query('entry') ? 'edit' : 'add')));
        $r->validate(['confirmed' => 'accepted']);

        return response()->json(DB::transaction(function () use ($r, $staff, $s) {
            $ctx = $s->register->context;
            $ctx->lock();
            $ref = $r->query('entry');
            $id = $ref ? $this->resolve('timeline', $ref) : null;
            if ($id) {
                DB::table('staff_timeline')->where('staff_id', $staff)->where('id', $id)->firstOrFail();
            }
            if ($r->isMethod('DELETE')) {
                abort_unless($id, 404);
                DB::table('staff_timeline')->where('staff_id', $staff)->where('id', $id)->delete();
            } else {
                $v = $r->validate(['title' => 'required|string|max:200', 'timeline_date' => 'required|date_format:Y-m-d', 'description' => 'required|string|max:300', 'status' => 'required|in:yes,no', 'document' => 'nullable|file|max:5120|mimes:pdf,jpg,jpeg,png,doc,docx']);
                unset($v['document']);
                if ($r->hasFile('document')) {
                    $v['document'] = $r->file('document')->store('hr-private/timeline', 'local');
                }
                if ($id) {
                    DB::table('staff_timeline')->where('staff_id', $staff)->where('id', $id)->update($v);
                } else {
                    $id = DB::table('staff_timeline')->insertGetId($v + ['staff_id' => $staff, 'date' => today()->toDateString(), 'document' => '']);
                }
            }
            $ctx->audit($r->isMethod('DELETE') ? 'delete' : 'update', 'staff timeline', $id);

            return ['message' => 'Timeline updated'];
        }));
    }

    public function timelineDocument(Request $r)
    {
        $staff = $this->profileStaff($r);
        $this->service->register->authorize('staff_timeline.view');
        $id = $this->resolve('timeline', $r->query('entry'));
        $path = DB::table('staff_timeline')->where('staff_id', $staff)->where('id', $id)->when($staff === $r->user()->staff_id, fn ($q) => $q->where('status', 'yes'))->value('document');
        abort_unless(is_string($path) && preg_match('~^hr-private/timeline/[a-zA-Z0-9]+\.[a-zA-Z0-9]+$~D', $path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'timeline.'.pathinfo($path, PATHINFO_EXTENSION));
    }

    public function export(Request $r,string $key,string $format,ReportExport $export)
    {
        $d = $this->indexData($r,$key);
        $rows = [];
        foreach ($d['rows'] as $row) {
            $values = [];
            foreach ($d['fields'] as $f => $spec) {
                $v = $row['values'][$f];
                $values[$spec[0]] = isset($spec[2]) ? ($d['choices'][$spec[2]][$v] ?? '') : $v;
            }if ($key === 'staff') {
                $values = array_intersect_key($values,array_flip(['Employee number', 'First name', 'Last name', 'Email', 'Phone', 'Department', 'Designation']));
            }$rows[] = $values + $row['extra'];
        }

return $export->download('human-resource-'.$key,$format,['rows' => $rows],[]);
    }
}
