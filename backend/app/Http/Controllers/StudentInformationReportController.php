<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentInformationReportController extends Controller
{
    private const GRANTS = [
        'student-register' => 'student_report',
        'class-section' => 'class_section_report',
        'guardian' => 'guardian_report',
        'history' => 'student_history',
        'student-login' => 'student_login_credential_report',
        'parent-login' => 'student_login_credential_report',
        'class-subject' => 'class_subject_report',
        'admission' => 'admission_report',
        'sibling' => 'sibling_report',
        'student-profile' => 'student_profile',
        'gender-ratio' => 'student_gender_ratio_report',
        'teacher-ratio' => 'student_teacher_ratio_report',
        'online-admission' => 'online_admission_report',
    ];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month',
        'last_3_month' => 'Last 3 months', 'last_6_month' => 'Last 6 months',
        'last_12_month' => 'Last 12 months', 'this_year' => 'This year',
        'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    private const PROFILE = [
        'Roll number' => 'roll_no', 'First name' => 'firstname', 'Middle name' => 'middlename',
        'Last name' => 'lastname', 'Gender' => 'gender', 'Date of birth' => 'dob',
        'Category' => 'category', 'Religion' => 'religion', 'Caste' => 'cast',
        'Mobile number' => 'mobileno', 'Email' => 'email', 'Admission date' => 'admission_date',
        'Blood group' => 'blood_group', 'House' => 'house_name', 'Height' => 'height',
        'Weight' => 'weight', 'Measurement date' => 'measurement_date', 'Fees discount' => 'fees_discount',
        'Father name' => 'father_name', 'Father phone' => 'father_phone', 'Father occupation' => 'father_occupation',
        'Mother name' => 'mother_name', 'Mother phone' => 'mother_phone', 'Mother occupation' => 'mother_occupation',
        'Guardian is' => 'guardian_is', 'Guardian name' => 'guardian_name', 'Guardian relation' => 'guardian_relation',
        'Guardian phone' => 'guardian_phone', 'Guardian occupation' => 'guardian_occupation',
        'Guardian email' => 'guardian_email', 'Guardian address' => 'guardian_address',
        'Current address' => 'current_address', 'Permanent address' => 'permanent_address',
        'Route' => 'route_title', 'Hostel' => 'hostel_name', 'Room number' => 'room_no',
        'Bank account number' => 'bank_account_no', 'Bank name' => 'bank_name', 'IFSC code' => 'ifsc_code',
        'National identification number' => 'adhar_no', 'Local identification number' => 'samagra_id',
        'RTE' => 'rte', 'Previous school' => 'previous_school', 'Note' => 'note',
    ];

    private const FIELD_SETTINGS = [
        'roll_no' => 'roll_no', 'middlename' => 'middlename', 'lastname' => 'lastname',
        'category' => 'category', 'religion' => 'religion', 'cast' => 'cast',
        'mobileno' => 'mobile_no', 'email' => 'student_email', 'admission_date' => 'admission_date',
        'blood_group' => 'is_blood_group', 'house_name' => 'is_student_house', 'height' => 'student_height',
        'weight' => 'student_weight', 'measurement_date' => 'measurement_date',
        'father_name' => 'father_name', 'father_phone' => 'father_phone', 'father_occupation' => 'father_occupation',
        'mother_name' => 'mother_name', 'mother_phone' => 'mother_phone', 'mother_occupation' => 'mother_occupation',
        'guardian_name' => 'guardian_name', 'guardian_relation' => 'guardian_relation',
        'guardian_phone' => 'guardian_phone', 'guardian_occupation' => 'guardian_occupation',
        'guardian_email' => 'guardian_email', 'guardian_address' => 'guardian_address',
        'current_address' => 'current_address', 'permanent_address' => 'permanent_address',
        'route_title' => 'route_list', 'bank_account_no' => 'bank_account_no', 'bank_name' => 'bank_name',
        'ifsc_code' => 'ifsc_code', 'adhar_no' => 'national_identification_no', 'samagra_id' => 'local_identification_no',
        'previous_school' => 'previous_school_details', 'note' => 'student_note',
    ];

    public function __construct(private StudentRegister $register, private AcademicReference $refs) {}

    private function ref(string $type, int $id): string
    {
        return $this->refs->make('student-report-'.$type, $id);
    }

    private function id(string $type, string $ref): int
    {
        return $this->refs->resolve('student-report-'.$type, $ref);
    }

    private function pairs(): Builder
    {
        return $this->register->pairs();
    }

    private function options(string $kind): array
    {
        $pairs = $this->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']);
        $choices = fn (array $items) => collect($items)->map(fn ($label, $key) => ['ref' => (string) $key, 'name' => (string) $label])->values()->all();
        $options = [
            'class' => $pairs->unique('class_id')->map(fn ($r) => ['ref' => $this->ref('class', $r->class_id), 'name' => $r->class])->values()->all(),
            'section' => $pairs->map(fn ($r) => ['ref' => $this->ref('section', $r->section_id), 'class_ref' => $this->ref('class', $r->class_id), 'name' => $r->section])->values()->all(),
        ];
        if ($kind === 'student-register') {
            $options['category'] = DB::table('categories')->orderBy('category')->get(['id', 'category'])->map(fn ($r) => ['ref' => $this->ref('category', $r->id), 'name' => $r->category])->all();
            $options['gender'] = $choices(['Male' => 'Male', 'Female' => 'Female', 'Other' => 'Other']);
            $options['rte'] = $choices(['yes' => 'Yes', 'no' => 'No']);
        }
        if (in_array($kind, ['admission', 'student-profile'], true)) {
            $options['search_type'] = $choices(self::PERIODS);
        }
        if ($kind === 'history') {
            $scope = $this->pairs()->select('cs.class_id', 'cs.section_id')->distinct();
            $dates = DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
                ->joinSub($scope, 'scope', fn ($join) => $join->on('scope.class_id', '=', 'e.class_id')->on('scope.section_id', '=', 'e.section_id'))
                ->whereNotNull('s.admission_date')->distinct()->pluck('s.admission_date');
            $years = $dates->map(fn ($date) => substr($date, 0, 4))->filter(fn ($year) => (int) $year >= 1900)->unique()->sortDesc()->values()->all();
            $options['year'] = $choices(array_combine($years, $years));
        }
        if ($kind === 'online-admission') {
            $options['admission_status'] = $choices(['0' => 'Pending', '1' => 'Admitted']);
        }

        return $options;
    }

    private function filterPair(Builder $query, array $filters, string $alias): Builder
    {
        foreach (['class', 'section'] as $key) {
            if (! empty($filters[$key])) {
                $query->where($alias.'.'.$key.'_id', $this->id($key, $filters[$key]));
            }
        }

        return $query;
    }

    private function range(array $filters): array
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

    private function search(Builder $query, array $filters, array $columns): void
    {
        if (! empty($filters['q'])) {
            $query->where(function ($where) use ($filters, $columns) {
                foreach ($columns as $column) {
                    $where->orWhere($column, 'like', '%'.$filters['q'].'%');
                }
            });
        }
    }

    private function students(array $filters): Builder
    {
        $query = $this->register->enrolled()->where('e.is_alumni', 0)
            ->leftJoin('categories as cat', 'cat.id', '=', 's.category_id')
            ->select('s.id as student_key', 'e.id as enrollment_key', 'e.class_id', 'e.section_id', 'p.class', 'p.section', 'cat.category')
            ->addSelect(array_map(fn ($column) => 's.'.$column, [
                'parent_id', 'admission_no', 'firstname', 'middlename', 'lastname', 'admission_date', 'dob',
                'gender', 'mobileno', 'rte', 'adhar_no', 'samagra_id', 'father_name', 'father_phone',
                'mother_name', 'mother_phone', 'guardian_name', 'guardian_relation', 'guardian_phone',
            ]));
        $this->filterPair($query, $filters, 'e');
        $this->search($query, $filters, ['s.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.mobileno', 's.guardian_name']);

        return $query;
    }

    private function name(object $r): string
    {
        return trim(implode(' ', array_filter([$r->firstname, $r->middlename, $r->lastname])));
    }

    private function common(object $r): array
    {
        return ['Admission no' => $r->admission_no, 'Student name' => $this->name($r), 'Class / section' => trim($r->class.' '.$r->section)];
    }

    private function ratio(int $a, int $b): string
    {
        if (! $a || ! $b) {
            return $a.':'.$b;
        }
        $x = $a;
        $y = $b;
        while ($y) {
            [$x, $y] = [$y, $x % $y];
        }

        return intdiv($a, $x).':'.intdiv($b, $x);
    }

    private function counts(string $kind, array $filters): array
    {
        $counts = $this->register->enrolled()->where('e.is_alumni', 0)->select('e.class_id', 'e.section_id')
            ->selectRaw("count(distinct s.id) as students, count(distinct case when lower(s.gender) = 'male' then s.id end) as boys, count(distinct case when lower(s.gender) = 'female' then s.id end) as girls")
            ->groupBy('e.class_id', 'e.section_id');
        $teachers = DB::table('subject_timetable as t')->join('staff as st', 'st.id', '=', 't.staff_id')
            ->join('subject_group_subjects as course', 'course.id', '=', 't.subject_group_subject_id')
            ->where('t.session_id', $this->register->context->required())->where('st.is_active', 1)
            ->select('t.class_id', 't.section_id')->selectRaw('count(distinct t.staff_id) as teachers')->groupBy('t.class_id', 't.section_id');
        $query = $this->pairs()->leftJoinSub($counts, 'n', fn ($join) => $join->on('n.class_id', '=', 'cs.class_id')->on('n.section_id', '=', 'cs.section_id'))
            ->leftJoinSub($teachers, 't', fn ($join) => $join->on('t.class_id', '=', 'cs.class_id')->on('t.section_id', '=', 'cs.section_id'))
            ->select('cs.class_id', 'cs.section_id', 'c.class', 'sec.section', 'n.students', 'n.boys', 'n.girls', 't.teachers')->orderBy('c.class')->orderBy('sec.section');
        $this->filterPair($query, $filters, 'cs');
        $this->search($query, $filters, ['c.class', 'sec.section']);
        $rows = $query->get()->map(function ($r) use ($kind) {
            $base = ['Class / section' => $r->class.' '.$r->section, 'Students' => (int) $r->students];

            return match ($kind) {
                'gender-ratio' => $base + ['Boys' => (int) $r->boys, 'Girls' => (int) $r->girls, 'Boys / girls ratio' => $this->ratio((int) $r->boys, (int) $r->girls)],
                'teacher-ratio' => $base + ['Assigned teachers' => (int) $r->teachers, 'Student / teacher ratio' => $this->ratio((int) $r->students, (int) $r->teachers)],
                default => $base + ['_class' => $this->ref('class', $r->class_id), '_section' => $this->ref('section', $r->section_id)],
            };
        });

        return $rows->all();
    }

    private function history(array $filters, bool $export): array
    {
        $scope = $this->pairs()->select('cs.class_id', 'cs.section_id')->distinct();
        $history = DB::table('student_session as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->joinSub($scope, 'p', fn ($join) => $join->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'));
        $this->filterPair($history, $filters, 'e');
        if (! empty($filters['year'])) {
            $history->whereYear('s.admission_date', $filters['year']);
        }
        $this->search($history, $filters, ['s.admission_no', 's.firstname', 's.lastname', 's.guardian_name']);
        if (empty($filters['class'])) {
            $history->whereRaw('1=0');
        }
        $ids = $history->select('s.id')->distinct();
        $query = DB::table('students as s')->whereIn('s.id', $ids)->select('s.id', 's.admission_no', 's.firstname', 's.middlename', 's.lastname', 's.admission_date', 's.mobileno', 's.guardian_name', 's.guardian_phone')->orderBy('s.admission_no')->orderBy('s.id');
        [$records,$total,$page,$last] = $this->paginate($query, $filters, $export);
        $sessions = DB::table('student_session as e')->join('academic_sessions as a', 'a.id', '=', 'e.session_id')
            ->join('classes as c', 'c.id', '=', 'e.class_id')->joinSub($scope, 'p', fn ($join) => $join->on('p.class_id', '=', 'e.class_id')->on('p.section_id', '=', 'e.section_id'))
            ->whereIn('e.student_id', $records->pluck('id'))->orderBy('a.session')->orderBy('e.id')
            ->get(['e.student_id', 'a.session', 'c.class'])->groupBy('student_id');
        $rows = $records->map(function ($r) use ($sessions) {
            $entries = $sessions[$r->id];
            $first = $entries->first();
            $last = $entries->last();

            return ['Admission no' => $r->admission_no, 'Student name' => $this->name($r), 'Admission date' => $r->admission_date,
                'Class start / end' => $first->class.' - '.$last->class, 'Session start / end' => $first->session.' - '.$last->session,
                'Years' => max(1, (int) substr($last->session, 0, 4) - (int) substr($first->session, 0, 4) + 1),
                'Mobile number' => $r->mobileno, 'Guardian name' => $r->guardian_name, 'Guardian phone' => $r->guardian_phone];
        });

        return [$rows->all(), $total, $page, $last];
    }

    private function timetable(array $filters): Builder
    {
        $query = $this->pairs()->join('subject_timetable as t', fn ($join) => $join->on('t.class_id', '=', 'cs.class_id')->on('t.section_id', '=', 'cs.section_id'))
            ->join('subject_group_subjects as course', 'course.id', '=', 't.subject_group_subject_id')
            ->join('subjects as sub', 'sub.id', '=', 'course.subject_id')->leftJoin('staff as st', 'st.id', '=', 't.staff_id')
            ->where('t.session_id', $this->register->context->required())
            ->select('c.class', 'sec.section', 'sub.name as subject', 'sub.code', 'st.name', 'st.surname', 't.day', 't.time_from', 't.time_to', 't.room_no')
            ->orderBy('sub.name')->orderBy('t.day')->orderBy('t.start_time')->orderBy('t.id');
        $this->filterPair($query, $filters, 'cs');
        $this->search($query, $filters, ['sub.name', 'st.name', 'st.surname']);

        return $query;
    }

    private function online(array $filters): Builder
    {
        $query = DB::table('online_admissions as o')->leftJoin('class_sections as cs', 'cs.id', '=', 'o.class_section_id')
            ->leftJoin('classes as c', 'c.id', '=', 'cs.class_id')->leftJoin('sections as sec', 'sec.id', '=', 'cs.section_id')
            ->when($this->register->context->restricted(), fn ($q) => $q->whereIn('o.class_section_id', $this->pairs()->select('cs.id')))
            ->select('o.reference_no', 'o.admission_no', 'o.firstname', 'o.middlename', 'o.lastname', 'c.class', 'sec.section', 'o.mobileno', 'o.dob', 'o.gender', 'o.form_status', 'o.paid_status', 'o.is_enroll')
            ->selectSub(DB::table('online_admission_payment as pay')->whereColumn('pay.online_admission_id', 'o.id')->selectRaw('coalesce(sum(pay.paid_amount),0)'), 'amount')
            ->orderByDesc('o.id');
        $this->filterPair($query, $filters, 'cs');
        if (isset($filters['admission_status'])) {
            $query->where('o.is_enroll', $filters['admission_status']);
        }
        $this->search($query, $filters, ['o.reference_no', 'o.admission_no', 'o.firstname', 'o.lastname']);

        return $query;
    }

    private function paginate(Builder $query, array $filters, bool $export): array
    {
        $total = (clone $query)->count();
        abort_if($export && $total > 5000, 422, 'Narrow filters before exporting more than 5,000 records.');
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);

        return [($export ? $query : $query->forPage($page, 25))->get(), $total, $page, $last];
    }

    private function roster(string $kind, array $filters, bool $export): array
    {
        $credentialReport = in_array($kind, ['student-login', 'parent-login'], true);
        $query = $this->students($credentialReport ? array_diff_key($filters, ['q' => true]) : $filters);
        if ($kind === 'student-register') {
            if (! empty($filters['category'])) {
                $query->where('s.category_id', $this->id('category', $filters['category']));
            }
            foreach (['gender', 'rte'] as $key) {
                if (! empty($filters[$key])) {
                    $query->where('s.'.$key, $filters[$key]);
                }
            }
        }
        if (in_array($kind, ['admission', 'student-profile'], true)) {
            [$from,$to] = $this->range($filters);
            $query->when($from, fn ($q) => $q->whereDate('s.admission_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('s.admission_date', '<=', $to));
        }
        if (in_array($kind, ['student-login', 'parent-login'], true)) {
            $portal = $kind === 'student-login' ? 'student' : 'parent';
            $accounts = DB::table('portal_users')->where('role', $portal)->selectRaw('min(id) as account_id')->groupBy($portal === 'student' ? 'user_id' : 'id');
            $key = $portal === 'student' ? 's.id' : 's.parent_id';
            $accounts->addSelect($portal === 'student' ? 'user_id as owner' : 'id as owner');
            $query->leftJoinSub($accounts, 'account', 'account.owner', '=', $key)
                ->leftJoin('portal_users as u', 'u.id', '=', 'account.account_id')
                ->addSelect('u.username', 'u.is_active as account_active')
                ->selectSub(DB::table('users as modern')->whereColumn('modern.portal_user_id', 'u.id')->selectRaw('count(*)'), 'provisioned');
            $this->search($query, $filters, ['s.admission_no', 's.firstname', 's.lastname', 'u.username']);
        }
        if ($kind === 'sibling') {
            $query->where('s.parent_id', '>', 0);
            $visibleSiblings = $this->register->enrolled()->where('e.is_alumni', 0)->select('s.id as sibling_id', 's.parent_id');
            $query->whereExists(fn ($q) => $q->selectRaw('1')->fromSub($visibleSiblings, 'sibling')->whereColumn('sibling.parent_id', 's.parent_id')->whereColumn('sibling.sibling_id', '!=', 's.id'));
        }
        if ($kind === 'student-profile') {
            $query->leftJoin('school_houses as house', 'house.id', '=', 's.school_house_id')
                ->leftJoin('route_pickup_point as rp', 'rp.id', '=', 'e.route_pickup_point_id')
                ->leftJoin('transport_route as tr', 'tr.id', '=', 'rp.transport_route_id')
                ->leftJoin('hostel_rooms as room', 'room.id', '=', 'e.hostel_room_id')
                ->leftJoin('hostel as h', 'h.id', '=', 'room.hostel_id')
                ->addSelect('house.house_name', 'tr.route_title', 'h.hostel_name', 'room.room_no', 'e.fees_discount');
            $derived = ['category', 'house_name', 'route_title', 'hostel_name', 'room_no', 'fees_discount'];
            $query->addSelect(array_map(fn ($column) => 's.'.$column, array_diff(array_values(self::PROFILE), $derived)));
        }
        $query->orderBy('s.admission_no')->orderBy('e.id');
        [$records,$total,$page,$last] = $this->paginate($query, $filters, $export);
        $custom = collect();
        $saved = collect();
        if (in_array($kind, ['student-register', 'student-profile'], true)) {
            $custom = DB::table('custom_fields')->where('belong_to', 'students')->where('is_active', 1)->where('visible_on_table', 1)->orderBy('weight')->orderBy('id')->get(['id', 'name']);
            $saved = DB::table('custom_field_values')->whereIn('belong_table_id', $records->pluck('student_key'))->whereIn('custom_field_id', $custom->pluck('id'))->get(['belong_table_id', 'custom_field_id', 'field_value'])->groupBy('belong_table_id');
        }
        $settings = DB::table('sch_settings')->first();
        $siblings = collect();
        if ($kind === 'sibling') {
            $siblings = $this->register->enrolled()->where('e.is_alumni', 0)->whereIn('s.parent_id', $records->pluck('parent_id'))
                ->get(['s.id', 's.parent_id', 's.firstname', 's.middlename', 's.lastname', 's.admission_no', 'p.class', 'p.section'])->unique('id')->groupBy('parent_id');
        }
        $rows = $records->map(function ($r) use ($kind, $custom, $saved, $settings, $siblings) {
            $row = $this->common($r);
            $row += match ($kind) {
                'guardian' => ['Mobile number' => $r->mobileno, 'Guardian name' => $r->guardian_name, 'Guardian relation' => $r->guardian_relation, 'Guardian phone' => $r->guardian_phone, 'Father name' => $r->father_name, 'Father phone' => $r->father_phone, 'Mother name' => $r->mother_name, 'Mother phone' => $r->mother_phone],
                'student-login', 'parent-login' => ['Username' => $r->username, 'Account status' => ! $r->username ? 'Not created' : ($r->account_active === 'yes' ? 'Active' : 'Disabled'), 'Modern login' => $r->provisioned ? 'Provisioned' : 'Not provisioned'],
                'sibling' => ['Father name' => $r->father_name, 'Mother name' => $r->mother_name, 'Guardian name' => $r->guardian_name, 'Guardian phone' => $r->guardian_phone, 'Siblings' => ($siblings[$r->parent_id] ?? collect())->filter(fn ($s) => $s->id !== $r->student_key)->map(fn ($s) => $this->name($s).' ('.$s->class.' '.$s->section.')')->implode('; '), 'Admission date' => $r->admission_date, 'Gender' => $r->gender],
                'student-profile' => collect(self::PROFILE)->filter(fn ($field) => ! isset(self::FIELD_SETTINGS[$field]) || ! isset($settings->{self::FIELD_SETTINGS[$field]}) || (bool) $settings->{self::FIELD_SETTINGS[$field]})->map(fn ($field) => $r->$field)->all(),
                default => ['Father name' => $r->father_name, 'Date of birth' => $r->dob, 'Admission date' => $r->admission_date, 'Gender' => $r->gender, 'Category' => $r->category, 'Mobile number' => $r->mobileno] + ($kind === 'student-register' ? ['Local identification number' => $r->samagra_id, 'National identification number' => $r->adhar_no, 'RTE' => $r->rte] : []),
            };
            $values = ($saved[$r->student_key] ?? collect())->pluck('field_value', 'custom_field_id');
            foreach ($custom as $field) {
                $label = 'Custom: '.$field->name;
                while (array_key_exists($label, $row)) {
                    $label .= ' *';
                }
                $row[$label] = $values[$field->id] ?? '';
            }

            return $row;
        });

        return [$rows->all(), $total, $page, $last];
    }

    private function report(Request $request, string $kind, bool $export = false): array
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->register->authorize(self::GRANTS[$kind].'.view');
        $filters = $request->validate([
            'class' => 'nullable|string|max:250', 'section' => 'nullable|string|max:250',
            'category' => 'nullable|string|max:250', 'gender' => 'nullable|string|max:30',
            'rte' => 'nullable|in:yes,no', 'year' => 'nullable|integer|min:1900|max:2200',
            'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'admission_status' => 'nullable|in:0,1', 'q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $required = match ($kind) {
            'student-register', 'student-profile','sibling','history' => ['class'],
            'guardian','student-login','parent-login','class-subject' => ['class', 'section'],
            'admission' => ['search_type'],
            default => [],
        };
        if (in_array($kind, ['admission', 'student-profile'], true) && ($filters['search_type'] ?? '') === 'period') {
            $required = array_merge($required, ['from', 'to']);
        }
        $missing = collect($required)->contains(fn ($key) => empty($filters[$key]));
        $totals = [];
        if ($missing) {
            [$rows,$total,$page,$last] = [[], 0, 1, 1];
        } elseif (in_array($kind, ['class-section', 'gender-ratio', 'teacher-ratio'], true)) {
            $all = $this->counts($kind, $filters);
            $total = count($all);
            abort_if($export && $total > 5000, 422, 'Narrow filters before exporting more than 5,000 records.');
            $summary = collect($all);
            $totals = ['Students' => $summary->sum('Students')];
            if ($kind === 'gender-ratio') {
                $boys = $summary->sum('Boys');
                $girls = $summary->sum('Girls');
                $totals += ['Boys' => $boys, 'Girls' => $girls, 'Boys / girls ratio' => $this->ratio($boys, $girls)];
            } elseif ($kind === 'teacher-ratio') {
                $teachers = $summary->sum('Assigned teachers');
                $totals += ['Assigned teachers' => $teachers, 'Student / teacher ratio' => $this->ratio($totals['Students'], $teachers)];
            }
            $last = max(1, (int) ceil($total / 25));
            $page = min($last, $filters['page'] ?? 1);
            $rows = $export ? $all : array_slice($all, ($page - 1) * 25, 25);
        } elseif ($kind === 'history') {
            [$rows,$total,$page,$last] = $this->history($filters, $export);
        } elseif ($kind === 'class-subject' || $kind === 'online-admission') {
            [$records,$total,$page,$last] = $this->paginate($kind === 'class-subject' ? $this->timetable($filters) : $this->online($filters), $filters, $export);
            $rows = $records->map(fn ($r) => $kind === 'class-subject'
                ? ['Class' => $r->class, 'Section' => $r->section, 'Subject' => trim($r->subject.' '.$r->code), 'Teacher' => trim($r->name.' '.$r->surname), 'Day' => $r->day, 'Time' => $r->time_from.' - '.$r->time_to, 'Room number' => $r->room_no]
                : ['Reference no' => $r->reference_no] + $this->common($r) + ['Mobile number' => $r->mobileno, 'Date of birth' => $r->dob, 'Gender' => $r->gender, 'Form status' => $r->form_status ? 'Submitted' : 'Not submitted', 'Payment status' => match ((int) $r->paid_status) {
                    1 => 'Paid', 2 => 'Processing', default => 'Unpaid'
                }, 'Enrolled' => $r->is_enroll ? 'Yes' : 'No', 'Amount' => $r->amount])->all();
        } else {
            [$rows,$total,$page,$last] = $this->roster($kind, $filters, $export);
        }
        $headers = $rows ? array_values(array_filter(array_keys($rows[0]), fn ($key) => ! str_starts_with($key, '_'))) : null;

        return ['rows' => $rows, 'headers' => $headers, 'total' => $total, 'page' => $page, 'last_page' => $last, 'options' => $this->options($kind), 'totals' => ['Records' => $total] + $totals, 'school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->report($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->report($request, $kind, true), $request->only(['from', 'to']));
    }

    public function classStudents(Request $request): JsonResponse
    {
        $this->register->authorize('class_section_report.view');
        $filters = $request->validate(['class' => 'required|string|max:250', 'section' => 'required|string|max:250', 'page' => 'nullable|integer|min:1|max:10000']);
        [$records,$total,$page,$last] = $this->paginate($this->students($filters)->orderBy('s.admission_no')->orderBy('e.id'), $filters, false);

        return response()->json(['rows' => $records->map(fn ($r) => $this->common($r) + ['Gender' => $r->gender, 'Mobile number' => $r->mobileno])->all(), 'total' => $total, 'page' => $page, 'last_page' => $last]);
    }
}
