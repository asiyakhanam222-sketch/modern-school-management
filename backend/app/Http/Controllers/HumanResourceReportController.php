<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\FeeLedger;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HumanResourceReportController extends Controller
{
    private const GRANTS = [
        'staff' => 'staff_report.view',
        'payroll' => 'payroll_report.view',
        'leave-request' => 'staff_leave_request_report.view',
        'my-leave' => 'my_leave_request_report.view',
    ];

    private const STAFF_FIELDS = [
        'Father name' => 'father_name', 'Mother name' => 'mother_name',
        'Email' => 'email', 'Gender' => 'gender', 'Date of birth' => 'dob',
        'Joining date' => 'date_of_joining', 'Phone' => 'contact_no',
        'Emergency contact' => 'emergency_contact_no', 'Marital status' => 'marital_status',
        'Current address' => 'local_address', 'Permanent address' => 'permanent_address',
        'Qualification' => 'qualification', 'Work experience' => 'work_exp',
        'Note' => 'note', 'EPF number' => 'epf_no', 'Basic salary' => 'basic_salary',
        'Contract type' => 'contract_type', 'Work shift' => 'shift', 'Work location' => 'location',
    ];

    private const BANK_FIELDS = [
        'Account title' => 'account_title', 'Bank account number' => 'bank_account_no',
        'Bank name' => 'bank_name', 'IFSC code' => 'ifsc_code', 'Bank branch' => 'bank_branch',
    ];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month',
        'last_3_month' => 'Last 3 months', 'last_6_month' => 'Last 6 months',
        'last_12_month' => 'Last 12 months', 'this_year' => 'This year',
        'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function staff(): Builder
    {
        // One active role per employee; avoid duplicating payroll and leave aggregates.
        $role = DB::table('staff_roles')->where('is_active', 1)->select('staff_id')->selectRaw('min(role_id) as role_id')->groupBy('staff_id');
        $query = DB::table('staff as s')
            ->leftJoinSub($role, 'sr', 'sr.staff_id', '=', 's.id')
            ->leftJoin('roles as r', 'r.id', '=', 'sr.role_id')
            ->leftJoin('staff_designation as d', 'd.id', '=', 's.designation')
            ->leftJoin('department as department', 'department.id', '=', 's.department');
        if (! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled') {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_roles as protected_role')->whereColumn('protected_role.staff_id', 's.id')->where('protected_role.role_id', 7));
        }

        return $query;
    }

    private function choices(array $values): array
    {
        return collect($values)->map(fn ($name, $ref) => ['ref' => (string) $ref, 'name' => (string) $name])->values()->all();
    }

    private function options(string $kind): array
    {
        $visible = $this->staff();
        if ($kind === 'staff' || $kind === 'payroll') {
            $roles = DB::table('roles')->orderBy('name');
            if (! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled') {
                $roles->where('id', '!=', 7);
            }
            $options = ['role' => $roles->get(['id', 'name'])->map(fn ($r) => ['ref' => $this->refs->make('hr-roles', $r->id), 'name' => $r->name])->all()];
            if ($kind === 'staff') {
                return $options + [
                    'designation' => DB::table('staff_designation')->orderBy('designation')->get(['id', 'designation'])->map(fn ($r) => ['ref' => $this->refs->make('hr-designations', $r->id), 'name' => $r->designation])->all(),
                    'staff_status' => $this->choices(['active' => 'Active', 'inactive' => 'Inactive', 'both' => 'Both']),
                    'search_type' => $this->choices(self::PERIODS),
                ];
            }
            $years = $visible->join('staff_payslip as p', 'p.staff_id', '=', 's.id')->where('s.is_active', 1)->where('p.status', 'paid')->distinct()->orderByDesc('p.year')->pluck('p.year')->filter(fn ($year) => preg_match('/^\d{4}$/', $year))->all();

            return $options + [
                'month' => $this->choices(array_combine(self::MONTHS, self::MONTHS)),
                'year' => $this->choices(array_combine($years, $years)),
            ];
        }
        $options = ['leave_status' => $this->choices(['pending' => 'Pending', 'approved' => 'Approved', 'disapprove' => 'Disapproved'])];
        if ($kind === 'leave-request') {
            $options['staff'] = $visible->where('s.is_active', 1)->orderBy('s.name')->get(['s.id', 's.employee_id', 's.name', 's.surname'])->map(fn ($r) => ['ref' => $this->refs->make('hr-staff', $r->id), 'name' => trim("$r->name $r->surname").' ('.$r->employee_id.')'])->all();
        }

        return $options;
    }

    private function dateRange(array $filters): array
    {
        $today = CarbonImmutable::today();

        return match ($filters['search_type'] ?? '') {
            'today' => [$today, $today],
            'this_week' => [$today->startOfWeek(), $today->endOfWeek()],
            'last_week' => [$today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()],
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'last_3_month' => [$today->subMonthsNoOverflow(3), $today],
            'last_6_month' => [$today->subMonthsNoOverflow(6), $today],
            'last_12_month' => [$today->subMonthsNoOverflow(12), $today],
            'this_year' => [$today->startOfYear(), $today->endOfYear()],
            'last_year' => [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()],
            default => [$filters['from'] ?? null, $filters['to'] ?? null],
        };
    }

    private function query(string $kind, array $filters, Request $request): Builder
    {
        $query = $this->staff()->select('s.id as staff_key', 's.employee_id', 's.name', 's.surname', 'r.name as role_name', 'd.designation as designation_name', 'department.department_name');
        if (! empty($filters['role']) && in_array($kind, ['staff', 'payroll'], true)) {
            $query->where('sr.role_id', $this->refs->resolve('hr-roles', $filters['role']));
        }
        if ($kind === 'staff') {
            $query->addSelect(array_map(fn ($field) => 's.'.$field, array_values(self::STAFF_FIELDS + self::BANK_FIELDS)))->addSelect('s.is_active', 's.facebook', 's.twitter', 's.linkedin', 's.instagram');
            if (! empty($filters['designation'])) {
                $query->where('s.designation', $this->refs->resolve('hr-designations', $filters['designation']));
            }
            if (($filters['staff_status'] ?? 'both') !== 'both') {
                $query->where('s.is_active', $filters['staff_status'] === 'active' ? 1 : 0);
            }
            [$from, $to] = $this->dateRange($filters);
            if ($from) {
                $query->whereDate('s.date_of_joining', '>=', $from);
            }
            if ($to) {
                $query->whereDate('s.date_of_joining', '<=', $to);
            }
        } elseif ($kind === 'payroll') {
            $query->join('staff_payslip as p', 'p.staff_id', '=', 's.id')->where('s.is_active', 1)->where('p.status', 'paid')
                ->addSelect('p.id as payslip_number', 'p.month', 'p.year', 'p.basic', 'p.total_allowance', 'p.total_deduction', 'p.tax', 'p.net_salary', 'p.payment_mode');
            if (empty($filters['year'])) {
                $query->whereRaw('1=0');
            } else {
                $query->where('p.year', (string) $filters['year']);
            }
            if (! empty($filters['month'])) {
                $query->where('p.month', $filters['month']);
            }
        } else {
            $query->join('staff_leave_request as l', 'l.staff_id', '=', 's.id')->leftJoin('leave_types as t', 't.id', '=', 'l.leave_type_id')->where('s.is_active', 1)
                ->addSelect('l.id as leave_key', 't.type as leave_type', 's.date_of_joining', 'l.date', 'l.leave_from', 'l.leave_to', 'l.leave_days', 'l.half_day_leave', 'l.status');
            if ($kind === 'my-leave') {
                abort_unless($request->user()->staff_id, 403);
                $query->where('s.id', $request->user()->staff_id);
            } else {
                if (! empty($filters['staff'])) {
                    $query->where('s.id', $this->refs->resolve('hr-staff', $filters['staff']));
                }
                if (! empty($filters['joining_date'])) {
                    $query->whereDate('s.date_of_joining', $filters['joining_date']);
                }
            }
            if (! empty($filters['from'])) {
                $query->whereDate('l.leave_from', '>=', $filters['from']);
            }
            if (! empty($filters['to'])) {
                $query->whereDate('l.leave_from', '<=', $filters['to']);
            }
            if (! empty($filters['leave_status'])) {
                $status = $filters['leave_status'];
                $query->whereIn('l.status', $status === 'approved' ? ['approve', 'approved'] : [$status]);
            }
        }
        if (! empty($filters['q'])) {
            $query->where(function ($q) use ($filters) {
                foreach (['s.employee_id', 's.name', 's.surname', 'r.name', 'd.designation'] as $column) {
                    $q->orWhere($column, 'like', '%'.$filters['q'].'%');
                }
            });
        }

        return $query->orderBy('s.name')->orderBy('s.id')->when($kind === 'payroll', fn ($q) => $q->orderBy('p.id'))->when(str_contains($kind, 'leave'), fn ($q) => $q->orderByDesc('l.leave_from')->orderBy('l.id'));
    }

    private function staffRows($records): array
    {
        $ids = $records->pluck('staff_key');
        $allowances = DB::table('staff_leave_details as a')->join('leave_types as t', 't.id', '=', 'a.leave_type_id')->whereIn('a.staff_id', $ids)->get(['a.staff_id', 't.type', 'a.alloted_leave'])->groupBy('staff_id');
        $defs = DB::table('custom_fields')->where('belong_to', 'staff')->where('visible_on_table', 1)->where('is_active', 1)->orderBy('weight')->orderBy('id')->get(['id', 'name']);
        $values = DB::table('custom_field_values')->whereIn('belong_table_id', $ids)->whereIn('custom_field_id', $defs->pluck('id'))->get(['belong_table_id', 'custom_field_id', 'field_value'])->groupBy('belong_table_id');
        $rows = $records->map(function ($r) use ($allowances, $defs, $values) {
            $row = ['Staff ID' => $r->employee_id, 'Role' => $r->role_name, 'Designation' => $r->designation_name, 'Department' => $r->department_name, 'Name' => trim("$r->name $r->surname")];
            foreach (self::STAFF_FIELDS as $label => $field) {
                $row[$label] = $r->$field;
            }
            $row['Leaves'] = ($allowances[$r->staff_key] ?? collect())->map(fn ($a) => $a->type.': '.$a->alloted_leave)->implode('; ');
            foreach (self::BANK_FIELDS as $label => $field) {
                $row[$label] = $r->$field;
            }
            $row['Social media links'] = implode(' · ', array_filter([$r->facebook, $r->twitter, $r->linkedin, $r->instagram]));
            $row['Employment'] = $r->is_active ? 'Active' : 'Inactive';
            $saved = ($values[$r->staff_key] ?? collect())->pluck('field_value', 'custom_field_id');
            foreach ($defs as $def) {
                $label = 'Custom: '.$def->name;
                if (array_key_exists($label, $row)) {
                    $label .= ' (additional)';
                }
                while (array_key_exists($label, $row)) {
                    $label .= ' *';
                }
                $row[$label] = $saved[$def->id] ?? '';
            }

            return $row;
        })->all();
        $headers = array_keys($rows[0] ?? (['Staff ID' => null, 'Role' => null, 'Designation' => null, 'Department' => null, 'Name' => null] + self::STAFF_FIELDS + ['Leaves' => null] + self::BANK_FIELDS + ['Social media links' => null, 'Employment' => null]));

        return [$rows, $headers];
    }

    private function payrollRow(object $r): array
    {
        return ['Name' => trim("$r->name $r->surname").' ('.$r->employee_id.')', 'Role' => $r->role_name, 'Designation' => $r->designation_name, 'Month / year' => $r->month.' '.$r->year, 'Payslip number' => (string) $r->payslip_number, 'Payment mode' => $r->payment_mode, 'Basic salary' => $r->basic, 'Earnings' => $r->total_allowance, 'Deduction' => $r->total_deduction, 'Gross salary' => FeeLedger::money(FeeLedger::cents($r->basic) + FeeLedger::cents($r->total_allowance) - FeeLedger::cents($r->total_deduction)), 'Tax' => $r->tax, 'Net salary' => $r->net_salary];
    }

    private function leaveRow(object $r, string $kind): array
    {
        return ['Staff' => trim("$r->name $r->surname").' ('.$r->employee_id.')', 'Leave type' => $r->leave_type, 'Half day' => strtolower((string) $r->half_day_leave) === 'yes' ? 'Yes' : 'No']
            + ($kind === 'leave-request' ? ['Joining date' => $r->date_of_joining] : [])
            + ['Apply date' => $r->date, 'Leave from' => $r->leave_from, 'Leave to' => $r->leave_to, 'Days' => $r->leave_days, 'Status' => match ($r->status) {
                'approve','approved' => 'Approved','disapprove' => 'Disapproved',default => ucfirst($r->status)
            }];
    }

    private function read(Request $request, string $kind, bool $export = false): array
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->register->authorize(self::GRANTS[$kind]);
        $filters = $request->validate([
            'q' => 'nullable|string|max:150', 'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'staff_status' => 'nullable|in:active,inactive,both', 'role' => 'nullable|string|max:250', 'designation' => 'nullable|string|max:250',
            'month' => 'nullable|in:'.implode(',', self::MONTHS), 'year' => 'nullable|integer|min:1900|max:2200',
            'staff' => 'nullable|string|max:250', 'joining_date' => 'nullable|date_format:Y-m-d', 'leave_status' => 'nullable|in:pending,approved,disapprove',
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $query = $this->query($kind, $filters, $request);
        $total = (clone $query)->count();
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);
        abort_if($export && $total > 5000, 422, 'Narrow your filters before exporting more than 5,000 records.');
        $totals = ['Records' => $total];
        if ($kind === 'payroll') {
            $sums = (clone $query)->reorder()->select([])->selectRaw('sum(p.basic) as basic_sum, sum(p.total_allowance) as allowances_sum, sum(p.total_deduction) as deductions_sum, sum(p.net_salary) as net_sum, sum(p.tax) as tax_sum')->first();
            $totals += ['Basic salary' => FeeLedger::money(FeeLedger::cents($sums->basic_sum ?? 0)), 'Earnings' => FeeLedger::money(FeeLedger::cents($sums->allowances_sum ?? 0)), 'Deduction' => FeeLedger::money(FeeLedger::cents($sums->deductions_sum ?? 0)), 'Gross salary' => FeeLedger::money(FeeLedger::cents($sums->basic_sum ?? 0) + FeeLedger::cents($sums->allowances_sum ?? 0) - FeeLedger::cents($sums->deductions_sum ?? 0)), 'Tax' => FeeLedger::money(FeeLedger::cents($sums->tax_sum ?? 0)), 'Net salary' => FeeLedger::money(FeeLedger::cents($sums->net_sum ?? 0))];
        }
        $records = ($export ? $query : $query->forPage($page, 25))->get();
        $headers = null;
        if ($kind === 'staff') {
            [$rows,$headers] = $this->staffRows($records);
        } elseif ($kind === 'payroll') {
            $rows = $records->map(fn ($r) => $this->payrollRow($r))->all();
        } else {
            $rows = $records->map(fn ($r) => $this->leaveRow($r, $kind))->all();
        }

        return ['rows' => $rows, 'headers' => $headers, 'total' => $total, 'page' => $page, 'last_page' => $last, 'options' => $this->options($kind), 'totals' => $totals, 'school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->read($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->read($request, $kind, true), $request->only(['from', 'to']));
    }
}
