<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceReportController extends Controller
{
    public const GRANTS = [
        'student-monthly' => 'attendance_report',
        'student-type' => 'student_attendance_type_report',
        'daily-attendance' => 'daily_attendance_report',
        'student-daywise' => 'daily_attendance_report',
        'staff-daywise' => 'staff_attendance_report',
        'staff-monthly' => 'staff_attendance_report',
        'period-monthly' => 'student_period_attendance_report',
        'student-period' => 'student_period_attendance_report',
        'biometric-log' => 'biometric_attendance_log',
    ];

    private const PRESENT = ['present', 'late', 'late_with_excuse', 'half_day'];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month', 'last_3_month' => 'Last 3 months',
        'last_6_month' => 'Last 6 months', 'last_12_month' => 'Last 12 months',
        'this_year' => 'This year', 'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function settings(): ?object
    {
        return DB::table('sch_settings')->orderBy('id')->first(['attendence_type', 'biometric', 'start_month', 'timezone', 'low_attendance_limit', 'name', 'currency']);
    }

    private function enabled(string $kind): bool
    {
        $settings = $this->settings();

        return match ($kind) {
            'student-monthly', 'student-type', 'daily-attendance', 'student-daywise' => ! (bool) $settings?->attendence_type,
            'period-monthly', 'student-period' => (bool) $settings?->attendence_type,
            'biometric-log' => (bool) $settings?->biometric,
            default => true,
        };
    }

    public function catalog(): JsonResponse
    {
        $policy = $this->register->context->policy;
        abort_unless($policy->user()['portal'] === 'staff', 403);
        $authorized = array_filter(self::GRANTS, fn ($grant) => $policy->has($grant.'.view'));
        abort_unless($authorized, 403);

        return response()->json(['enabled' => array_values(array_filter(array_keys($authorized), fn ($kind) => $this->enabled($kind)))]);
    }

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('attendance-report-'.$kind, $id);
    }

    private function id(string $kind, string $ref): int
    {
        return $this->refs->resolve('attendance-report-'.$kind, $ref);
    }

    private function choices(array $values): array
    {
        return collect($values)->map(fn ($name, $ref) => ['ref' => (string) $ref, 'name' => (string) $name])->values()->all();
    }

    private function today(): CarbonImmutable
    {
        $zone = $this->settings()?->timezone;

        return CarbonImmutable::today(in_array($zone, timezone_identifiers_list(), true) ? $zone : config('app.timezone'));
    }

    private function studentQuery(array $filters): Builder
    {
        $query = $this->register->sessionRecords()->where('e.is_alumni', 0);
        foreach (['class', 'section'] as $key) {
            if (! empty($filters[$key])) {
                $query->where('e.'.$key.'_id', $this->id($key, $filters[$key]));
            }
        }
        if (! empty($filters['student'])) {
            $query->where('e.id', $this->id('student', $filters['student']));
        }
        if (! empty($filters['q'])) {
            $query->where(function ($where) use ($filters) {
                foreach (['s.firstname', 's.middlename', 's.lastname', 's.admission_no', 's.roll_no'] as $field) {
                    $where->orWhere($field, 'like', '%'.$filters['q'].'%');
                }
            });
        }

        return $query;
    }

    private function staffQuery(array $filters): Builder
    {
        $roles = DB::table('staff_roles')->where('is_active', 1)->select('staff_id')->selectRaw('min(role_id) as role_id')->groupBy('staff_id');
        $query = DB::table('staff as s')->leftJoinSub($roles, 'sr', 's.id', '=', 'sr.staff_id')->leftJoin('roles as r', 'r.id', '=', 'sr.role_id');
        if (! $this->register->context->policy->has('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled') {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('staff_roles as protected_role')->whereColumn('protected_role.staff_id', 's.id')->where('protected_role.role_id', 7));
        }
        if (! empty($filters['role'])) {
            $query->where('sr.role_id', $this->id('role', $filters['role']));
        }
        if (! empty($filters['q'])) {
            $query->where(fn ($q) => $q->where('s.name', 'like', '%'.$filters['q'].'%')->orWhere('s.surname', 'like', '%'.$filters['q'].'%')->orWhere('s.employee_id', 'like', '%'.$filters['q'].'%'));
        }

        return $query;
    }

    private function periods(): Builder
    {
        return DB::table('subject_timetable as t')
            ->join('subject_group_subjects as course', 'course.id', '=', 't.subject_group_subject_id')
            ->join('subjects as subject', 'subject.id', '=', 'course.subject_id')
            ->where('t.session_id', $this->register->context->required())
            ->joinSub($this->register->pairs()->select('cs.class_id', 'cs.section_id')->distinct(), 'scope', fn ($join) => $join->on('scope.class_id', '=', 't.class_id')->on('scope.section_id', '=', 't.section_id'));
    }

    private function options(string $kind): array
    {
        $today = $this->today();
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[$month] = $today->startOfMonth()->setMonth($month)->format('F');
        }
        $years = range((int) $today->year + 1, (int) $today->year - 15);
        $options = ['month' => $this->choices($months), 'year' => $this->choices(array_combine($years, $years)), 'search_type' => $this->choices(self::PERIODS), 'source' => $this->choices(['manual' => 'Manual', 'qr' => 'QR code / Barcode', 'biometric' => 'Biometric'])];
        if (str_starts_with($kind, 'staff-')) {
            $options['role'] = $this->staffQuery([])->whereNotNull('r.id')->distinct()->orderBy('r.name')->get(['r.id', 'r.name'])->map(fn ($row) => ['ref' => $this->ref('role', $row->id), 'name' => $row->name])->all();

            return $options;
        }
        $pairs = $this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);
        $options['class'] = $pairs->unique('class_id')->map(fn ($row) => ['ref' => $this->ref('class', $row->class_id), 'name' => $row->class])->values()->all();
        $options['section'] = $pairs->map(fn ($row) => ['ref' => $this->ref('section', $row->section_id), 'class_ref' => $this->ref('class', $row->class_id), 'name' => $row->section])->all();
        if ($kind === 'student-type') {
            $options['attendance_type'] = DB::table('attendence_type')->where('is_active', 'yes')->orderBy('id')->get(['id', 'type'])->map(fn ($row) => ['ref' => $this->ref('type', $row->id), 'name' => $row->type])->all();
        }
        if ($this->register->context->current() && in_array($kind, ['student-period', 'period-monthly'], true)) {
            $options['subject'] = $this->periods()->distinct()->orderBy('subject.name')->get(['t.class_id', 't.section_id', 'subject.id', 'subject.name'])->map(fn ($row) => ['ref' => $this->ref('subject', $row->id), 'class_ref' => $this->ref('class', $row->class_id), 'section_ref' => $this->ref('section', $row->section_id), 'name' => $row->name])->all();
            if ($kind === 'student-period') {
                $options['student'] = $this->studentQuery([])->orderBy('s.admission_no')->get(['e.id', 'e.class_id', 'e.section_id', 's.admission_no', 's.firstname', 's.middlename', 's.lastname'])->map(fn ($row) => ['ref' => $this->ref('student', $row->id), 'class_ref' => $this->ref('class', $row->class_id), 'section_ref' => $this->ref('section', $row->section_id), 'name' => $this->studentName($row).' ('.$row->admission_no.')'])->all();
            }
        }

        return $options;
    }

    private function studentName(object $row): string
    {
        return trim(implode(' ', array_filter([$row->firstname, $row->middlename, $row->lastname])));
    }

    private function common(object $row, bool $staff): array
    {
        if ($staff) {
            return ['Staff ID' => $row->employee_id, 'Name' => trim($row->name.' '.$row->surname), 'Role' => $row->role];
        }

        return ['Admission no' => $row->admission_no, 'Roll number' => $row->roll_no, 'Student name' => $this->studentName($row), 'Class / section' => $row->class.' '.$row->section];
    }

    private function roster(array $filters, bool $staff): Collection
    {
        if ($staff) {
            return $this->staffQuery($filters)->orderBy('s.employee_id')->get(['s.id as person', 's.employee_id', 's.name', 's.surname', 'r.name as role']);
        }

        return $this->studentQuery($filters)->orderBy('s.admission_no')->orderBy('e.id')->get(['e.id as person', 'e.class_id', 'e.section_id', 's.admission_no', 's.roll_no', 's.firstname', 's.middlename', 's.lastname', 's.gender', 's.father_name', 's.dob', 's.admission_date', 's.mobileno', 'p.class', 'p.section']);
    }

    private function marks(Collection $people, bool $staff, string $from, string $to): Builder
    {
        $table = $staff ? 'staff_attendance' : 'student_attendences';
        $relation = $staff ? 'staff_id' : 'student_session_id';
        $typeTable = $staff ? 'staff_attendance_type' : 'attendence_type';
        $typeColumn = $staff ? 'staff_attendance_type_id' : 'attendence_type_id';

        return DB::table($table.' as a')->leftJoin($typeTable.' as type', 'type.id', '=', 'a.'.$typeColumn)
            ->whereIn('a.'.$relation, $people->pluck('person'))->whereBetween('a.date', [$from, $to])
            ->orderBy('a.date')->orderBy('a.id')->select('a.*', 'a.'.$relation.' as person', 'type.type as status', 'type.long_lang_name as status_key');
    }

    private function month(array $filters, bool $period): array
    {
        $year = (int) ($filters['year'] ?? $this->today()->year);
        if ($period) {
            $session = DB::table('academic_sessions')->where('id', $this->register->context->required())->value('session');
            if (preg_match('/^(\d{4})/', (string) $session, $match)) {
                $year = (int) $match[1] + ((int) $filters['month'] < (int) ($this->settings()?->start_month ?: 1) ? 1 : 0);
            }
        }
        $start = CarbonImmutable::create($year, (int) $filters['month'], 1)->startOfDay();

        return [$start, $start->endOfMonth()];
    }

    private function dates(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dates = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    private function range(array $filters): array
    {
        $today = $this->today();

        return match ($filters['search_type'] ?? 'this_week') {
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
            'period' => [CarbonImmutable::parse($filters['from']), CarbonImmutable::parse($filters['to'])],
        };
    }

    private function monthly(Collection $people, array $filters, bool $staff): array
    {
        [$start, $end] = $this->month($filters, false);
        $dates = $this->dates($start, $end);
        $marks = $this->marks($people, $staff, $start->toDateString(), $end->toDateString())->get()->groupBy('person');
        $types = DB::table($staff ? 'staff_attendance_type' : 'attendence_type')->orderBy('id')->get(['type', 'long_lang_name']);
        $rows = [];
        foreach ($people as $person) {
            $days = $marks->get($person->person, collect())->groupBy('date');
            // One mark per person per day. Detect conflicting legacy rows instead of inflating totals.
            $valid = $days->filter(fn ($items) => $items->count() === 1)->map(fn ($items) => $items->first());
            $present = $valid->whereIn('status_key', self::PRESENT)->count();
            $absent = $valid->where('status_key', 'absent')->count();
            $percent = $present + $absent ? round(100 * $present / ($present + $absent)) : null;
            $row = $this->common($person, $staff) + ['Gross present %' => $percent, 'Recorded days' => $valid->count()];
            foreach ($types as $type) {
                $row[$type->type] = $valid->where('status_key', $type->long_lang_name)->count();
            }
            foreach ($dates as $date) {
                $items = $days->get($date, collect());
                $row[substr($date, 8)] = $items->count() > 1 ? 'Conflict' : ($items->first()?->status ?? '—');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function daywise(Collection $people, array $filters, bool $staff, bool $biometric): array
    {
        $date = $filters['date'] ?? $this->today()->toDateString();
        $query = $this->marks($people, $staff, $biometric ? '1900-01-01' : $date, $biometric ? $this->today()->toDateString() : $date);
        if ($biometric) {
            $query->where('a.biometric_attendence', 1);
        } elseif (! empty($filters['source'])) {
            match ($filters['source']) {
                'manual' => $query->where(fn ($q) => $q->whereNull('a.biometric_attendence')->orWhere('a.biometric_attendence', 0))->where('a.qrcode_attendance', 0),
                'qr' => $query->where('a.qrcode_attendance', 1),
                'biometric' => $query->where('a.biometric_attendence', 1),
            };
        }
        $byId = $people->keyBy('person');

        return $query->get()->map(function ($mark) use ($byId, $staff, $biometric) {
            $person = $byId->get($mark->person);
            $device = json_decode((string) $mark->biometric_device_data, true);
            $device = is_array($device) ? $device : [];
            $value = fn ($key) => is_scalar($device[$key] ?? null) ? (string) $device[$key] : '';
            $common = $this->common($person, $staff);
            if ($biometric) {
                return $common + ['Punch in' => $mark->created_at, 'Device serial number' => $value('serial_number'), 'IP address' => $value('ip')];
            }

            return $common + ['Attendance' => $mark->status, 'Date' => $mark->date, 'Source' => $mark->biometric_attendence ? 'Biometric' : ($mark->qrcode_attendance ? 'QR code / Barcode' : 'Manual'), 'Entry time' => $mark->in_time, 'Exit time' => $mark->out_time, 'IP address' => $value('ip'), 'Agent' => $mark->user_agent, 'Scan location' => implode(' / ', array_filter([$value('country'), $value('region'), $value('city')])), 'Remark' => $mark->remark];
        })->all();
    }

    private function daily(Collection $people, array $filters): array
    {
        $date = $filters['date'];
        $marks = $this->marks($people, false, $date, $date)->get()->groupBy('person');
        $groups = $people->groupBy(fn ($person) => $person->class_id.':'.$person->section_id);
        $rows = [];
        foreach ($groups as $members) {
            $row = ['Class / section' => $members->first()->class.' '.$members->first()->section, 'Total present' => 0, 'Male present' => 0, 'Female present' => 0, 'Total absent' => 0, 'Male absent' => 0, 'Female absent' => 0, 'Unmarked' => 0, 'Conflicts' => 0];
            foreach ($members as $student) {
                $items = $marks->get($student->person, collect());
                if ($items->count() > 1) {
                    $row['Conflicts']++;

                    continue;
                }
                $key = $items->first()?->status_key;
                if ($key === null) {
                    $row['Unmarked']++;

                    continue;
                }
                $status = in_array($key, self::PRESENT, true) ? 'present' : ($key === 'absent' ? 'absent' : null);
                if ($status === null) {
                    continue;
                }
                $row['Total '.$status]++;
                $gender = ucfirst(strtolower((string) $student->gender));
                if (in_array($gender, ['Male', 'Female'], true)) {
                    $row[$gender.' '.$status]++;
                }
            }
            $denominator = $row['Total present'] + $row['Total absent'];
            $row['Present %'] = $denominator ? round(100 * $row['Total present'] / $denominator) : 0;
            $row['Absent %'] = $denominator ? round(100 * $row['Total absent'] / $denominator) : 0;
            $rows[] = $row;
        }

        return $rows;
    }

    private function typeReport(Collection $people, array $filters): array
    {
        [$start, $end] = $this->range($filters);
        abort_if($start->diffInDays($end) > 370, 422, 'Choose a period of at most one year.');
        $marks = $this->marks($people, false, $start->toDateString(), $end->toDateString())
            ->where('a.attendence_type_id', $this->id('type', $filters['attendance_type']))->get()->groupBy('person');

        return $people->filter(fn ($person) => $marks->has($person->person))->map(fn ($person) => $this->common($person, false) + [
            'Father name' => $person->father_name, 'Date of birth' => $person->dob, 'Admission date' => $person->admission_date,
            'Gender' => $person->gender, 'Mobile number' => $person->mobileno, 'Count' => $marks[$person->person]->unique('date')->count(),
        ])->values()->all();
    }

    private function periodReport(Collection $people, array $filters, bool $individual): array
    {
        [$start, $end] = $this->month($filters, true);
        $dates = $this->dates($start, $end);
        $timetable = $this->periods()->where('t.class_id', $this->id('class', $filters['class']))->where('t.section_id', $this->id('section', $filters['section']))
            ->when(! empty($filters['subject']), fn ($query) => $query->where('subject.id', $this->id('subject', $filters['subject'])))
            ->orderBy('t.time_from')->get(['t.id', 't.day', 't.time_from', 't.time_to', 'subject.name as subject']);
        $marks = DB::table('student_subject_attendances as a')->leftJoin('attendence_type as type', 'type.id', '=', 'a.attendence_type_id')
            ->whereIn('a.student_session_id', $people->pluck('person'))->whereIn('a.subject_timetable_id', $timetable->pluck('id'))
            ->whereBetween('a.date', [$start->toDateString(), $end->toDateString()])
            ->get(['a.student_session_id', 'a.date', 'a.subject_timetable_id', 'type.type as status'])->groupBy(fn ($mark) => $mark->student_session_id.':'.$mark->date.':'.$mark->subject_timetable_id);
        $rows = [];
        foreach ($people as $person) {
            $row = $this->common($person, false);
            foreach ($dates as $date) {
                $day = CarbonImmutable::parse($date)->format('l');
                $items = $timetable->filter(fn ($period) => strcasecmp($period->day, $day) === 0);
                $value = $items->map(function ($period) use ($marks, $person, $date) {
                    $records = $marks->get($person->person.':'.$date.':'.$period->id, collect());
                    $status = $records->count() > 1 ? 'Conflict' : ($records->first()?->status ?? 'Not marked');

                    return $period->subject.' '.substr($period->time_from, 0, 5).'–'.substr($period->time_to, 0, 5).': '.$status;
                })->implode('; ');
                if ($individual) {
                    $rows[] = $this->common($person, false) + ['Date' => $date, 'Day' => $day, 'Period attendance' => $value ?: 'No scheduled periods'];
                } else {
                    $row[substr($date, 8)] = $value ?: '—';
                }
            }
            if (! $individual) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function report(Request $request, string $kind, bool $export = false): array
    {
        $this->register->authorize(self::GRANTS[$kind].'.view');
        abort_unless($this->enabled($kind), 404, 'This report is not enabled in school settings.');
        $filters = $request->validate([
            'class' => 'nullable|string|max:250', 'section' => 'nullable|string|max:250', 'student' => 'nullable|string|max:250',
            'role' => 'nullable|string|max:250', 'subject' => 'nullable|string|max:250', 'attendance_type' => 'nullable|string|max:250',
            'month' => 'nullable|integer|between:1,12', 'year' => 'nullable|integer|between:1900,2100', 'date' => 'nullable|date_format:Y-m-d',
            'source' => 'nullable|in:manual,qr,biometric', 'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:100000',
        ]);
        foreach (['class', 'section', 'student', 'role', 'subject', 'attendance_type'] as $field) {
            if (! empty($filters[$field])) {
                $this->id($field === 'attendance_type' ? 'type' : $field, $filters[$field]);
            }
        }
        $required = match ($kind) {
            'student-monthly' => ['class', 'section', 'month', 'year'],
            'student-type' => ['class', 'section', 'attendance_type', 'search_type'],
            'daily-attendance', 'staff-daywise' => ['date'],
            'student-daywise' => ['class', 'section', 'date'],
            'staff-monthly' => ['month', 'year'],
            'period-monthly' => ['class', 'section', 'month'],
            'student-period' => ['class', 'section', 'student', 'month'],
            default => [],
        };
        if ($kind === 'student-type' && ($filters['search_type'] ?? '') === 'period') {
            $required = [...$required, 'from', 'to'];
        }
        $staff = str_starts_with($kind, 'staff-');
        $options = $this->options($kind);
        $rows = [];
        if (($staff || $this->register->context->current()) && ! collect($required)->contains(fn ($key) => empty($filters[$key]))) {
            $people = $this->roster($filters, $staff);
            $rows = match ($kind) {
                'student-monthly', 'staff-monthly' => $this->monthly($people, $filters, $staff),
                'student-daywise', 'staff-daywise', 'biometric-log' => $this->daywise($people, $filters, $staff, $kind === 'biometric-log'),
                'student-type' => $this->typeReport($people, $filters),
                'daily-attendance' => $this->daily($people, $filters),
                'period-monthly', 'student-period' => $this->periodReport($people, $filters, $kind === 'student-period'),
            };
        }
        $total = count($rows);
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);
        abort_if($export && $total > 5000, 422, 'Narrow filters before exporting more than 5,000 records.');
        $totals = ['Records' => $total];
        if ($kind === 'daily-attendance') {
            $present = array_sum(array_column($rows, 'Total present'));
            $absent = array_sum(array_column($rows, 'Total absent'));
            $totals += ['Present' => $present, 'Absent' => $absent, 'Present %' => $present + $absent ? round(100 * $present / ($present + $absent)) : 0, 'Unmarked' => array_sum(array_column($rows, 'Unmarked'))];
        }

        return ['rows' => $export ? $rows : array_slice($rows, ($page - 1) * 25, 25), 'headers' => $rows ? array_map('strval', array_keys($rows[0])) : null, 'total' => $total, 'page' => $page, 'last_page' => $last, 'options' => $options, 'totals' => $totals, 'school' => $this->settings()];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        $data = $this->report($request, $kind);
        // Only public school label is needed by exports; avoid returning settings.
        $data['attendance_limit'] = (float) ($kind === 'staff-monthly' ? 75 : ($data['school']?->low_attendance_limit ?? 75));
        unset($data['school']);

        return response()->json($data);
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind, $format, $this->report($request, $kind, true), $request->only(['from', 'to']));
    }
}
