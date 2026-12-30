<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\FeeLedger;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinanceReportController extends Controller
{
    public const GRANTS = [
        'balance-statement' => 'balance_fees_statement',
        'daily-collection' => 'daily_collection_report',
        'fees-statement' => 'fees_statement',
        'balance-fees' => 'balance_fees_report',
        'fee-collections' => 'fees_collection_report',
        'online-fees' => 'online_fees_collection_report',
        'balance-remarks' => 'balance_fees_report_with_remark',
        'income' => 'income_report',
        'expense' => 'expense_report',
        'finance-payroll' => 'payroll_report',
        'income-group' => 'income_group_report',
        'expense-group' => 'expense_group_report',
        'admission-fees' => 'online_admission_fees_collection_report',
        'due-fees' => 'due_fees_report',
        'cash-balance' => 'income_expense_balance_report',
    ];

    private const LEDGER = [
        'balance-statement', 'daily-collection', 'fees-statement', 'balance-fees', 'fee-collections',
        'online-fees', 'balance-remarks', 'due-fees',
    ];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month', 'last_3_month' => 'Last 3 months',
        'last_6_month' => 'Last 6 months', 'last_12_month' => 'Last 12 months',
        'this_year' => 'This year', 'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    public function __construct(private StudentRegister $register, private AcademicReference $refs, private FeeLedger $ledger) {}

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('finance-report-'.$kind, $id);
    }

    private function id(string $kind, string $ref): int
    {
        return $this->refs->resolve('finance-report-'.$kind, $ref);
    }

    private function choices(array $values): array
    {
        return collect($values)->map(fn ($name, $key) => ['ref' => (string) $key, 'name' => $name])->values()->all();
    }

    private function dateRange(array $filters): array
    {
        $today = CarbonImmutable::today();
        [$from, $to] = match ($filters['search_type'] ?? '') {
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

        return [$from instanceof CarbonImmutable ? $from->toDateString() : $from, $to instanceof CarbonImmutable ? $to->toDateString() : $to];
    }

    private function cashHead(string $kind): array
    {
        return str_starts_with($kind, 'income') ? ['income_head', 'income_category', 'income_head_id', 'income'] : ['expense_head', 'exp_category', 'exp_head_id', 'expenses'];
    }

    private function name(object $row): string
    {
        return trim(implode(' ', array_filter([$row->firstname, $row->middlename ?? null, $row->lastname])));
    }

    private function options(string $kind): array
    {
        $options = ['search_type' => $this->choices(self::PERIODS)];
        if (in_array($kind, self::LEDGER, true)) {
            $pairs = $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);
            $options['class'] = $pairs->unique('class_id')->map(fn ($r) => ['ref' => $this->ref('class', $r->class_id), 'name' => $r->class])->values()->all();
            $options['section'] = $pairs->map(fn ($r) => ['ref' => $this->ref('section', $r->section_id), 'name' => $r->section, 'class_ref' => $this->ref('class', $r->class_id)])->all();
            if ($kind === 'fees-statement') {
                $options['student'] = $this->register->enrolled()->orderBy('s.firstname')->get(['e.id', 'e.class_id', 'e.section_id', 's.firstname', 's.middlename', 's.lastname', 's.admission_no'])->map(fn ($r) => [
                    'ref' => $this->ref('student', $r->id), 'name' => $this->name($r).' ('.$r->admission_no.')',
                    'class_ref' => $this->ref('class', $r->class_id), 'section_ref' => $this->ref('section', $r->section_id),
                ])->all();
            }
            $options['fee_status'] = $this->choices(['all' => 'All', 'balance' => 'Balance', 'paid' => 'Paid']);
            if ($kind === 'fee-collections') {
                $options['fee_type'] = DB::table('feetype')->orderBy('type')->get(['id', 'type', 'code'])->map(fn ($r) => ['ref' => $this->ref('fee-type', $r->id), 'name' => $r->type.' ('.$r->code.')'])->push(['ref' => 'transport', 'name' => 'Transport fees'])->all();
                $options['collector'] = DB::table('staff')->orderBy('name')->get(['id', 'name', 'surname'])->map(fn ($r) => ['ref' => $this->ref('collector', $r->id), 'name' => trim($r->name.' '.$r->surname)])->all();
                $options['group_by'] = $this->choices(['class' => 'Class', 'collection' => 'Collector', 'mode' => 'Payment mode']);
            }
        }
        if (in_array($kind, ['income-group', 'expense-group'], true)) {
            [$headTable, $headName] = $this->cashHead($kind);
            $options['head'] = DB::table($headTable)->where('is_deleted', 'no')->orderBy($headName)->get(['id', $headName])->map(fn ($r) => ['ref' => $this->ref($headTable, $r->id), 'name' => $r->$headName])->all();
        }

        return $options;
    }

    private function cents($value): int
    {
        return FeeLedger::cents($value);
    }

    private function money(int $value): string
    {
        return FeeLedger::money($value);
    }

    private function matchesDate(string $date, ?string $from, ?string $to): bool
    {
        return (! $from || $date >= $from) && (! $to || $date <= $to);
    }

    private function students(array $range): array
    {
        return $this->register->sessionRecords()
            ->when(isset($range['class_id']), fn ($q) => $q->where('e.class_id', $range['class_id']))
            ->when(isset($range['section_id']), fn ($q) => $q->where('e.section_id', $range['section_id']))
            ->when(isset($range['enrollment']), fn ($q) => $q->where('e.id', $range['enrollment']))
            ->leftJoin('categories as cat', 'cat.id', '=', 's.category_id')
            ->select('e.id', 'p.class', 'p.section', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.roll_no', 's.father_name', 's.mobileno', 's.is_active', 'e.is_leave', 'cat.category', 's.rte')->get()->keyBy('id')->all();
    }

    private function studentColumns(object $student): array
    {
        return ['Admission no' => $student->admission_no, 'Student' => $this->name($student), 'Class / section' => $student->class.' / '.$student->section];
    }

    private function ledgerRows(string $kind, array $filters, ?string $from, ?string $to): array
    {
        $range = [];
        foreach (['class' => 'class_id', 'section' => 'section_id', 'student' => 'enrollment'] as $key => $column) {
            if (! empty($filters[$key])) {
                $range[$column] = $this->id($key, $filters[$key]);
            }
        }
        $students = $this->students($range);
        $snapshot = $this->ledger->reportSnapshot($kind, $range);
        $rows = [];
        $receiptMode = in_array($kind, ['daily-collection', 'fee-collections', 'online-fees'], true);
        $summaryMode = in_array($kind, ['balance-fees', 'due-fees'], true);
        $aggregates = [];
        $collectors = DB::table('staff')->get(['id', 'name', 'surname'])->keyBy('id');
        $types = DB::table('fee_groups_feetype')->pluck('feetype_id', 'id');
        $selectedType = ! empty($filters['fee_type']) && $filters['fee_type'] !== 'transport' ? $this->id('fee-type', $filters['fee_type']) : null;
        $collector = ! empty($filters['collector']) ? $this->id('collector', $filters['collector']) : null;

        foreach ($snapshot as $item) {
            $charge = $item['record'];
            $student = $students[$charge->enrollment] ?? null;
            if (! $student) {
                continue;
            }
            $identity = $this->studentColumns($student);
            if ($summaryMode) {
                $aggregate = $aggregates[$charge->enrollment] ?? ['charge' => 0, 'paid' => 0, 'discount' => 0, 'fine' => 0, 'due' => 0, 'fine_due' => 0];
                foreach (array_keys($aggregate) as $key) {
                    $aggregate[$key] += $item[$key];
                }
                $aggregates[$charge->enrollment] = $aggregate;

                continue;
            }
            if ($receiptMode) {
                if (($filters['fee_type'] ?? '') === 'transport' && ! $charge->transport || $selectedType && ($charge->transport || (int) ($types[$charge->line] ?? 0) !== $selectedType)) {
                    continue;
                }
                foreach ($item['entries'] as $number => $entry) {
                    $date = (string) $entry['date'];
                    $mode = (string) ($entry['payment_mode'] ?? '');
                    if (! $this->matchesDate($date, $from, $to) || $collector && $collector !== (int) ($entry['received_by'] ?? 0)) {
                        continue;
                    }
                    if ($kind === 'online-fees' && in_array(strtolower($mode), ['cash', 'cheque', 'dd', ''], true)) {
                        continue;
                    }
                    $staff = $collectors[$entry['received_by'] ?? 0] ?? null;
                    $principal = $this->cents($entry['amount']);
                    $fine = $this->cents($entry['amount_fine'] ?? 0);
                    $rows[] = ['Payment ID' => $charge->deposit.'/'.$number, 'Date' => $date] + $identity + [
                        'Fee type' => $charge->group_name.' / '.$charge->type,
                        'Collector' => $staff ? trim($staff->name.' '.$staff->surname) : ($entry['collected_by'] ?? ''),
                        'Mode' => $mode, 'Description' => $entry['description'] ?? '',
                        'Paid' => $this->money($principal), 'Discount' => $this->money($this->cents($entry['amount_discount'] ?? 0)),
                        'Fine' => $this->money($fine), 'Received' => $this->money($principal + $fine),
                    ];
                }

                continue;
            }
            if (in_array($kind, ['balance-statement', 'balance-remarks'], true) && ($item['due'] <= 0 || ! $charge->due_date || $charge->due_date > today()->toDateString())) {
                continue;
            }
            $entries = collect($item['entries']);
            $row = $identity + [
                'Father name' => $student->father_name, 'Mobile' => $student->mobileno, 'Roll number' => $student->roll_no,
                'Category' => $student->category, 'RTE' => $student->rte,
                'Fee group' => $charge->group_name, 'Fee code' => $charge->fee_code ?? $charge->type,
                'Due date' => $charge->due_date,
                'Status' => $item['forwarded'] ? 'Carried forward' : ($item['due'] <= 0 ? 'Paid' : ($item['paid'] || $item['discount'] ? 'Partial' : 'Unpaid')),
                'Charge' => $this->money($item['charge']), 'Payment IDs' => $entries->keys()->map(fn ($number) => $charge->deposit.'/'.$number)->implode(', '),
                'Mode' => $entries->pluck('payment_mode')->implode(', '), 'Payment date' => $entries->pluck('date')->implode(', '),
                'Receipt breakdown' => $entries->map(fn ($entry, $number) => $charge->deposit.'/'.$number.' — '.$this->money($this->cents($entry['amount'])).' paid / '.$this->money($this->cents($entry['amount_discount'] ?? 0)).' discount / '.$this->money($this->cents($entry['amount_fine'] ?? 0)).' fine')->implode('; '),
                'Discount' => $this->money($item['discount']), 'Fine' => $this->money($item['fine']),
                'Paid' => $this->money($item['paid']), 'Balance' => $this->money($item['due']),
            ];
            if ($kind === 'balance-remarks') {
                $row['Remark'] = ''; // Legacy printed blank space for handwritten remarks.
            }
            $rows[] = $row;
        }

        if ($summaryMode) {
            foreach ($students as $id => $student) {
                if ($student->is_active !== 'yes' || $student->is_leave) {
                    continue;
                }
                $amounts = $aggregates[$id] ?? array_fill_keys(['charge', 'paid', 'discount', 'fine', 'due', 'fine_due'], 0);
                $status = $filters['fee_status'] ?? 'all';
                if ($status === 'balance' && $amounts['due'] <= 0 || $status === 'paid' && $amounts['due'] > 0) {
                    continue;
                }
                $row = $this->studentColumns($student) + ['Mobile' => $student->mobileno, 'Roll number' => $student->roll_no, 'Father name' => $student->father_name,
                    'Charge' => $this->money($amounts['charge']), 'Paid' => $this->money($amounts['paid']), 'Discount' => $this->money($amounts['discount']),
                    'Fine' => $this->money($amounts['fine']), 'Balance' => $this->money($amounts['due'])];
                if ($kind === 'due-fees') {
                    $row['Outstanding fine'] = $this->money($amounts['fine_due']);
                    $row['Total outstanding'] = $this->money(max(0, $amounts['due']) + $amounts['fine_due']);
                }
                $rows[] = $row;
            }
        }

        if ($receiptMode) {
            $rows = collect($rows)->sortByDesc('Date')->values()->all();
        }

        return $rows;
    }

    private function cashRows(string $kind, array $filters, ?string $from, ?string $to): array
    {
        $rows = [];
        foreach ($kind === 'cash-balance' ? ['income', 'expense'] : [$kind] as $side) {
            [$headTable, $headName, $headKey, $table] = $this->cashHead($side);
            $query = DB::table($table.' as x')->leftJoin($headTable.' as h', 'h.id', '=', 'x.'.$headKey)->where('x.is_deleted', 'no')
                ->when($from, fn ($q) => $q->whereDate('x.date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('x.date', '<=', $to));
            if (! empty($filters['head']) && str_ends_with($kind, '-group')) {
                $query->where('x.'.$headKey, $this->id($headTable, $filters['head']));
            }
            foreach ($query->get(['x.name', 'x.invoice_no', 'x.date', 'x.amount', 'x.note', 'h.'.$headName.' as head']) as $item) {
                if ($kind === 'cash-balance') {
                    $rows[] = ['Date' => $item->date, 'Name' => $item->name, 'Head' => $item->head, 'Description' => $item->note,
                        'Income' => $this->money($side === 'income' ? $this->cents($item->amount) : 0), 'Expense' => $this->money($side === 'expense' ? $this->cents($item->amount) : 0)];
                } else {
                    $rows[] = ['Date' => $item->date, 'Head' => $item->head, 'Name' => $item->name, 'Invoice' => $item->invoice_no, 'Amount' => $this->money($this->cents($item->amount))];
                }
            }
        }

        return collect($rows)->sortBy('Date')->values()->all();
    }

    private function payrollRows(?string $from, ?string $to): array
    {
        $role = DB::table('staff_roles')->where('is_active', 1)->select('staff_id')->selectRaw('min(role_id) as role_id')->groupBy('staff_id');
        $query = DB::table('staff_payslip as p')->join('staff as s', 's.id', '=', 'p.staff_id')
            ->leftJoinSub($role, 'sr', 'sr.staff_id', '=', 's.id')->leftJoin('roles as r', 'r.id', '=', 'sr.role_id')
            ->leftJoin('staff_designation as d', 'd.id', '=', 's.designation')->where('p.status', 'paid')
            ->when($from, fn ($q) => $q->whereDate('p.payment_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('p.payment_date', '<=', $to));
        if (! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled') {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_roles as protected')->whereColumn('protected.staff_id', 's.id')->where('protected.role_id', 7));
        }

        return $query->orderBy('p.payment_date')->get(['s.name', 's.surname', 's.employee_id', 'r.name as role', 'd.designation', 'p.id', 'p.month', 'p.year', 'p.payment_date', 'p.basic', 'p.total_allowance', 'p.total_deduction', 'p.tax', 'p.net_salary'])->map(fn ($r) => [
            'Staff ID' => $r->employee_id, 'Name' => trim($r->name.' '.$r->surname), 'Role' => $r->role, 'Designation' => $r->designation,
            'Month / year' => $r->month.' '.$r->year, 'Payslip' => (string) $r->id, 'Payment date' => $r->payment_date,
            'Basic salary' => $this->money($this->cents($r->basic)), 'Earning' => $this->money($this->cents($r->total_allowance)),
            'Deduction' => $this->money($this->cents($r->total_deduction)), 'Gross salary' => $this->money($this->cents($r->basic) + $this->cents($r->total_allowance) - $this->cents($r->total_deduction)),
            'Tax' => $this->money($this->cents($r->tax)), 'Net salary' => $this->money($this->cents($r->net_salary)),
        ])->all();
    }

    private function admissionRows(?string $from, ?string $to): array
    {
        return DB::table('online_admission_payment as p')->join('online_admissions as o', 'o.id', '=', 'p.online_admission_id')
            ->leftJoin('class_sections as cs', 'cs.id', '=', 'o.class_section_id')->leftJoin('classes as c', 'c.id', '=', 'cs.class_id')->leftJoin('sections as sec', 'sec.id', '=', 'cs.section_id')
            ->when($this->register->context->restricted(), fn ($q) => $q->whereIn('o.class_section_id', $this->register->pairs()->select('cs.id')))
            ->when($from, fn ($q) => $q->whereDate('p.date', '>=', $from))->when($to, fn ($q) => $q->whereDate('p.date', '<=', $to))
            ->orderBy('p.date')->get(['o.reference_no', 'o.firstname', 'o.middlename', 'o.lastname', 'o.admission_no', 'o.email', 'o.mobileno', 'c.class', 'sec.section', 'p.payment_mode', 'p.transaction_id', 'p.date', 'p.paid_amount'])->map(fn ($r) => [
                'Reference no' => $r->reference_no, 'Name' => $this->name($r), 'Admission no' => $r->admission_no, 'Email' => $r->email, 'Mobile' => $r->mobileno,
                'Class / section' => trim($r->class.' / '.$r->section), 'Mode' => $r->payment_mode, 'Transaction ID' => $r->transaction_id, 'Date' => $r->date, 'Amount' => $this->money($this->cents($r->paid_amount)),
            ])->all();
    }

    private function report(Request $request, string $kind, bool $export = false): array
    {
        $this->register->authorize((self::GRANTS[$kind] ?? abort(404)).'.view');
        $filters = $request->validate([
            'class' => 'nullable|string|max:300', 'section' => 'nullable|string|max:300', 'student' => 'nullable|string|max:300',
            'head' => 'nullable|string|max:300', 'fee_type' => 'nullable|string|max:300', 'collector' => 'nullable|string|max:300',
            'group_by' => 'nullable|in:class,collection,mode', 'fee_status' => 'nullable|in:all,balance,paid',
            'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'day' => 'nullable|date_format:Y-m-d', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1',
        ]);
        $options = $this->options($kind);
        [$from, $to] = $this->dateRange($filters);
        $required = match ($kind) {
            'balance-statement', 'balance-remarks' => ['class', 'section'],
            'fees-statement' => ['class', 'section', 'student'],
            'balance-fees', 'due-fees' => ['fee_status'],
            'daily-collection' => ['from', 'to'],
            default => ['search_type'],
        };
        if (($filters['search_type'] ?? '') === 'period') {
            $required = array_merge($required, ['from', 'to']);
        }
        $ready = collect($required)->every(fn ($key) => ! empty($filters[$key]));
        $rows = ! $ready ? [] : match (true) {
            in_array($kind, self::LEDGER, true) => $this->ledgerRows($kind, $filters, $from, $to),
            $kind === 'finance-payroll' => $this->payrollRows($from, $to),
            $kind === 'admission-fees' => $this->admissionRows($from, $to),
            default => $this->cashRows($kind, $filters, $from, $to),
        };
        if (! empty($filters['q'])) {
            $term = mb_strtolower($filters['q']);
            $rows = array_values(array_filter($rows, fn ($row) => str_contains(mb_strtolower(implode(' ', array_map(fn ($value) => (string) $value, $row))), $term)));
        }
        if ($kind === 'daily-collection') {
            if (! empty($filters['day'])) {
                $rows = array_values(array_filter($rows, fn ($row) => $row['Date'] === $filters['day']));
            } elseif ($ready) {
                $days = collect($rows)->groupBy('Date');
                $start = CarbonImmutable::parse($from);
                $end = CarbonImmutable::parse($to);
                abort_if($start->diffInDays($end) > 3660, 422, 'Choose a daily collection period of ten years or less.');
                $rows = [];
                for ($date = $start; $date <= $end; $date = $date->addDay()) {
                    $day = $date->toDateString();
                    $group = $days->get($day, collect());
                    if (! empty($filters['q']) && $group->isEmpty()) {
                        continue;
                    }
                    $rows[] = ['Date' => $day, 'Transactions' => $group->count(),
                        'Received' => $this->money($group->sum(fn ($row) => $this->cents($row['Received'])))];
                }
            }
        }
        if ($kind === 'fee-collections' && ! empty($filters['group_by'])) {
            $column = ['class' => 'Class / section', 'collection' => 'Collector', 'mode' => 'Mode'][$filters['group_by']];
            $rows = collect($rows)->sortBy($column)->values()->all();
        }
        if ($kind === 'cash-balance') {
            $running = 0;
            foreach ($rows as &$row) {
                $running += $this->cents($row['Income']) - $this->cents($row['Expense']);
                $row['Overall balance'] = $this->money($running);
            }
            unset($row);
        }
        $totals = [];
        foreach (['Charge', 'Paid', 'Discount', 'Fine', 'Balance', 'Outstanding fine', 'Total outstanding', 'Received', 'Amount', 'Income', 'Expense', 'Basic salary', 'Earning', 'Deduction', 'Gross salary', 'Tax', 'Net salary'] as $column) {
            if (isset($rows[0][$column])) {
                $cents = array_sum(array_map(fn ($row) => str_starts_with((string) $row[$column], '-') ? -$this->cents(substr((string) $row[$column], 1)) : $this->cents($row[$column]), $rows));
                $totals[$column] = $this->money($cents);
            }
        }
        if (in_array($kind, ['income-group', 'expense-group'], true)) {
            $rows = collect($rows)->sortBy('Head')->values()->all();
            foreach (collect($rows)->groupBy('Head') as $label => $group) {
                $totals['Head: '.$label] = $this->money($group->sum(fn ($row) => $this->cents($row['Amount'])));
            }
        }
        if ($kind === 'cash-balance' && $rows) {
            $totals['Overall balance'] = $rows[count($rows) - 1]['Overall balance'];
        }
        if ($kind === 'daily-collection' && empty($filters['day'])) {
            $totals['Transactions'] = array_sum(array_column($rows, 'Transactions'));
        }
        if ($kind === 'fee-collections' && ! empty($filters['group_by'])) {
            foreach (collect($rows)->groupBy($column = ['class' => 'Class / section', 'collection' => 'Collector', 'mode' => 'Mode'][$filters['group_by']]) as $label => $group) {
                $totals[$column.': '.$label] = $this->money($group->sum(fn ($row) => $this->cents($row['Received'])));
            }
        }
        $total = count($rows);
        $last_page = max(1, (int) ceil($total / 25));
        $page = min($last_page, (int) ($filters['page'] ?? 1));
        $headers = array_keys($rows[0] ?? []);
        $rows = $export ? $rows : array_slice($rows, ($page - 1) * 25, 25);

        return compact('rows', 'totals', 'total', 'page', 'last_page', 'options') + ($headers ? ['headers' => $headers] : []) + ['school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->report($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->report($request, $kind, true), $request->only(['from', 'to']));
    }
}
