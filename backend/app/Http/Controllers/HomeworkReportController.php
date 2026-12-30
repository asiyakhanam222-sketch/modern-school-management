<?php

namespace App\Http\Controllers;

use App\Services\Academics\AcademicReference;
use App\Services\Lessons\LessonBase;
use App\Services\ReportExport;
use App\Services\StudentRegister;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HomeworkReportController extends Controller
{
    public const GRANTS = [
        'homework-summary' => 'homework',
        'homework-evaluation' => 'homehork_evaluation_report',
        'daily-assignment' => 'daily_assignment',
        'homework-marks' => 'homework_marks_report',
    ];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month',
        'last_3_month' => 'Last 3 months', 'last_6_month' => 'Last 6 months',
        'last_12_month' => 'Last 12 months', 'this_year' => 'This year',
        'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    public function __construct(private LessonBase $base, private StudentRegister $register, private AcademicReference $refs) {}

    private function authorizeReport(string $kind): void
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->register->authorize(self::GRANTS[$kind].'.view');
    }

    private function ref(string $kind, int $id): string
    {
        return $this->refs->make('homework-report-'.$kind, $id);
    }

    private function id(string $kind, string $ref): int
    {
        return $this->refs->resolve('homework-report-'.$kind, $ref);
    }

    private function courses(): Builder
    {
        return $this->base->courses($this->base->current())->addSelect('m.subject_id as legacy_subject_id');
    }

    private function options(): array
    {
        $options = ['class' => [], 'section' => [], 'group' => [], 'course' => []];
        // The class/section menu must also show classes before subjects are assigned.
        foreach ($this->register->pairs()->orderBy('c.class')->orderBy('sec.section')->get(['cs.class_id', 'cs.section_id', 'c.class', 'sec.section']) as $pair) {
            $class = $this->ref('class', $pair->class_id);
            $section = $this->ref('section', $pair->section_id);
            $options['class'][$class] = ['ref' => $class, 'name' => $pair->class];
            $options['section'][$class.$section] = ['ref' => $section, 'name' => $pair->section, 'class_ref' => $class];
        }
        foreach ($this->courses()->orderBy('c.class')->orderBy('sec.section')->orderBy('g.name')->orderBy('sub.name')->get() as $course) {
            $class = $this->ref('class', $course->class_id);
            $section = $this->ref('section', $course->section_id);
            $group = $this->ref('group', $course->group_id);
            $options['group'][$class.$section.$group] = ['ref' => $group, 'name' => $course->group_name, 'class_ref' => $class, 'section_ref' => $section];
            $ref = $this->ref('course', $course->course_id);
            $options['course'][$class.$section.$ref] = ['ref' => $ref, 'name' => $this->subject($course), 'class_ref' => $class, 'section_ref' => $section, 'group_ref' => $group];
        }
        $options = array_map('array_values', $options);
        $options['search_type'] = collect(self::PERIODS)->map(fn ($name, $ref) => compact('ref', 'name'))->values()->all();

        return $options;
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'class' => 'nullable|string|max:300', 'section' => 'nullable|string|max:300',
            'group' => 'nullable|string|max:300', 'course' => 'nullable|string|max:300',
            'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'from' => 'nullable|date_format:Y-m-d|required_if:search_type,period',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from|required_if:search_type,period',
            'q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000',
        ]);
    }

    private function ready(string $kind, array $filters): bool
    {
        $required = match ($kind) {
            'homework-evaluation' => ['class', 'section', 'group', 'course'],
            'daily-assignment' => ['class', 'section', 'group', 'course', 'search_type'],
            'homework-marks' => ['class'],
            default => [],
        };

        return collect($required)->every(fn ($key) => ! empty($filters[$key]));
    }

    private function scopedCourses(array $filters): Builder
    {
        $query = $this->courses();
        foreach (['class' => 'p.class_id', 'section' => 'p.section_id', 'group' => 'g.id', 'course' => 'm.id'] as $key => $column) {
            if (! empty($filters[$key])) {
                $query->where($column, $this->id($key, $filters[$key]));
            }
        }

        return $query;
    }

    private function homeworkQuery(array $filters): Builder
    {
        return DB::table('homework as h')
            ->joinSub($this->scopedCourses($filters), 'co', fn ($join) => $join
                ->on('co.class_id', '=', 'h.class_id')->on('co.section_id', '=', 'h.section_id')
                ->where(fn ($match) => $match->on('co.course_id', '=', 'h.subject_group_subject_id')
                    ->orWhere(fn ($legacy) => $legacy->whereNull('h.subject_group_subject_id')->on('co.legacy_subject_id', '=', 'h.subject_id'))))
            ->where('h.session_id', $this->base->current());
    }

    private function range(array $filters): array
    {
        $today = CarbonImmutable::parse($this->base->today());

        return match ($filters['search_type'] ?? 'this_year') {
            'today' => [$today, $today],
            'this_week' => [$today->startOfWeek(), $today->endOfWeek()],
            'last_week' => [$today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()],
            'this_month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'last_3_month' => [$today->subMonthsNoOverflow(3), $today],
            'last_6_month' => [$today->subMonthsNoOverflow(6), $today],
            'last_12_month' => [$today->subMonthsNoOverflow(12), $today],
            'last_year' => [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()],
            'period' => [CarbonImmutable::parse($filters['from']), CarbonImmutable::parse($filters['to'])],
            default => [$today->startOfYear(), $today->endOfYear()],
        };
    }

    private function dailyQuery(array $filters): Builder
    {
        [$from, $to] = $this->range($filters);

        return DB::table('daily_assignment as d')
            ->join('student_session as e', 'e.id', '=', 'd.student_session_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->joinSub($this->scopedCourses($filters), 'co', fn ($join) => $join
                ->on('co.class_id', '=', 'e.class_id')->on('co.section_id', '=', 'e.section_id')
                ->on('co.course_id', '=', 'd.subject_group_subject_id'))
            ->where('e.session_id', $this->base->current())
            ->whereBetween('d.date', [$from->toDateString(), $to->toDateString()]);
    }

    private function subject(object $row): string
    {
        return $row->subject.($row->code ? ' ('.$row->code.')' : '');
    }

    private function studentName(object $student): string
    {
        return trim(implode(' ', array_filter([$student->firstname, $student->middlename, $student->lastname])));
    }

    private function staffName(?int $id): string
    {
        if (! $id) {
            return '';
        }
        if (! $this->base->can('*') && DB::table('sch_settings')->value('superadmin_restriction') === 'disabled'
            && DB::table('staff_roles')->where('staff_id', $id)->where('role_id', 7)->exists()) {
            return '';
        }
        $staff = DB::table('staff')->where('id', $id)->first(['name', 'surname', 'employee_id']);

        return $staff ? trim($staff->name.' '.$staff->surname).' ('.$staff->employee_id.')' : '';
    }

    private function roster(object $homework): Collection
    {
        return $this->register->enrolled()
            ->where('e.class_id', $homework->class_id)->where('e.section_id', $homework->section_id)
            ->orderBy('s.firstname')->get(['e.id as enrollment', 's.*']);
    }

    private function submissions(object $homework, Collection $roster): Collection
    {
        return DB::table('submit_assignment')->where('homework_id', $homework->id)
            ->whereIn('student_id', $roster->pluck('id'))->orderByDesc('id')->get()->unique('student_id')->keyBy('student_id');
    }

    private function evaluations(object $homework, Collection $roster): Collection
    {
        return DB::table('homework_evaluation')->where('homework_id', $homework->id)
            ->whereIn('student_id', $roster->pluck('id'))->orderByDesc('id')->get()->groupBy('student_id');
    }

    private function evaluation(Collection $evaluations, object $student): ?object
    {
        $records = $evaluations->get($student->id, collect());

        return $records->firstWhere('student_session_id', $student->enrollment)
            ?? $records->whereNull('student_session_id')->first();
    }

    private function headers(string $kind): array
    {
        return match ($kind) {
            'homework-summary' => ['Class', 'Section', 'Subject group', 'Subject', 'Homework date', 'Submission date', 'Student count', 'Homework submitted', 'Pending students'],
            'homework-evaluation' => ['Subject', 'Homework date', 'Submission date', 'Complete / incomplete', 'Complete %'],
            'daily-assignment' => ['Student name', 'Class', 'Section', 'Total assignment'],
            'homework-marks' => ['Admission no', 'Student name', 'Roll no', 'Homework date', 'Submission date', 'Evaluation date', 'Total marks', 'Marks obtained', 'Note'],
        };
    }

    private function homeworkRecords(array $filters): Collection
    {
        return $this->homeworkQuery($filters)->orderByDesc('h.homework_date')->orderByDesc('h.id')
            ->get(['h.*', 'co.class', 'co.section', 'co.group_name', 'co.subject', 'co.code'])
            ->unique('id')->values();
    }

    private function homeworkRows(string $kind, array $filters): array
    {
        $rows = [];
        $homeworkRecords = $this->homeworkRecords($filters);
        if ($homeworkRecords->isEmpty()) {
            return [];
        }
        // Load the roster, submissions and evaluations once per report, not per assignment.
        $rosters = ($kind === 'homework-marks' ? $this->register->sessionRecords() : $this->register->enrolled())
            ->whereIn('e.class_id', $homeworkRecords->pluck('class_id')->unique())
            ->whereIn('e.section_id', $homeworkRecords->pluck('section_id')->unique())
            ->orderBy('s.firstname')->get(['e.id as enrollment', 'e.class_id as enrolled_class', 'e.section_id as enrolled_section', 's.*'])
            ->groupBy(fn ($student) => $student->enrolled_class.':'.$student->enrolled_section);
        $allEvaluations = $kind === 'homework-summary' ? collect() : DB::table('homework_evaluation')
            ->whereIn('homework_id', $homeworkRecords->pluck('id'))->orderByDesc('id')->get()->groupBy('homework_id');
        $allSubmissions = $kind !== 'homework-summary' ? collect() : DB::table('submit_assignment')
            ->whereIn('homework_id', $homeworkRecords->pluck('id'))->get(['homework_id', 'student_id'])->groupBy('homework_id');
        foreach ($homeworkRecords as $homework) {
            $roster = $rosters->get($homework->class_id.':'.$homework->section_id, collect());
            $evaluations = $allEvaluations->get($homework->id, collect())->groupBy('student_id');
            $ref = $this->ref('homework', $homework->id);
            $dates = ['Homework date' => $homework->homework_date, 'Submission date' => $homework->submit_date];
            if ($kind === 'homework-summary') {
                $submitted = $allSubmissions->get($homework->id, collect())->whereIn('student_id', $roster->pluck('id'))->unique('student_id')->count();
                $rows[] = ['Class' => $homework->class, 'Section' => $homework->section, 'Subject group' => $homework->group_name, 'Subject' => $this->subject($homework)]
                    + $dates + ['Student count' => $roster->count(), 'Homework submitted' => $submitted, 'Pending students' => $roster->count() - $submitted, '_ref' => $ref];
            } elseif ($kind === 'homework-evaluation') {
                $completed = $roster->filter(fn ($student) => $this->evaluation($evaluations, $student)?->status === 'completed')->count();
                $rows[] = ['Subject' => $this->subject($homework)] + $dates + [
                    'Complete / incomplete' => $completed.' / '.($roster->count() - $completed),
                    'Complete %' => $roster->count() ? round(100 * $completed / $roster->count(), 2) : 0,
                    '_ref' => $ref,
                ];
            } else {
                foreach ($roster as $student) {
                    $evaluation = $this->evaluation($evaluations, $student);
                    if (! $evaluation) {
                        continue;
                    }
                    $rows[] = ['Admission no' => $student->admission_no, 'Student name' => $this->studentName($student), 'Roll no' => $student->roll_no] + $dates + [
                        'Evaluation date' => $evaluation->date ?? $homework->evaluation_date,
                        'Total marks' => $homework->marks === null ? null : (float) $homework->marks,
                        'Marks obtained' => $evaluation->marks === null ? null : (float) $evaluation->marks,
                        'Note' => $this->base->plain($evaluation->note),
                    ];
                }
            }
        }

        return $rows;
    }

    private function dailyRows(array $filters): array
    {
        $records = $this->dailyQuery($filters)
            ->orderBy('s.firstname')->get(['d.id', 'e.id as enrollment', 's.firstname', 's.middlename', 's.lastname', 's.admission_no', 'co.class', 'co.section'])
            ->unique('id')->groupBy('enrollment');

        return $records->map(function ($group) {
            $student = $group->first();

            return ['Student name' => $this->studentName($student).' ('.$student->admission_no.')', 'Class' => $student->class, 'Section' => $student->section, 'Total assignment' => $group->count(), '_ref' => $this->ref('enrollment', $student->enrollment)];
        })->values()->all();
    }

    private function report(Request $request, string $kind, bool $all = false): array
    {
        $this->authorizeReport($kind);
        $filters = $this->filters($request);
        if (! $this->base->ctx->current()) {
            return ['headers' => $this->headers($kind), 'rows' => [], 'options' => [], 'total' => 0, 'page' => 1, 'last_page' => 1, 'notice' => 'Choose an academic session first to view homework reports.'];
        }
        $options = $this->options();
        $rows = [];
        if ($this->ready($kind, $filters)) {
            $rows = $kind === 'daily-assignment' ? $this->dailyRows($filters) : $this->homeworkRows($kind, $filters);
        }
        if (! empty($filters['q'])) {
            $rows = array_values(array_filter($rows, fn ($row) => collect($row)->except('_ref')->contains(fn ($value) => str_contains(mb_strtolower((string) $value), mb_strtolower($filters['q'])))));
        }
        $total = count($rows);
        $last = max(1, (int) ceil($total / 25));
        $page = min($last, $filters['page'] ?? 1);

        return ['headers' => $this->headers($kind), 'rows' => $all ? $rows : array_slice($rows, ($page - 1) * 25, 25), 'options' => $options, 'total' => $total, 'page' => $page, 'last_page' => $last, 'notice' => empty($options['course']) ? 'No subjects are linked to classes in this session yet. Set up subject groups in Academics to use the homework report filters.' : null];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->report($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind, $format, $this->report($request, $kind, true), $request->only(['from', 'to']));
    }

    private function homeworkDetail(string $reference): object
    {
        return $this->homeworkQuery([])->where('h.id', $this->id('homework', $reference))
            ->firstOrFail(['h.*', 'co.class', 'co.section', 'co.subject', 'co.code']);
    }

    public function detail(Request $request, string $kind): JsonResponse
    {
        $this->authorizeReport($kind);
        $reference = $request->validate(['ref' => 'required|string'])['ref'];
        if ($kind === 'daily-assignment') {
            $filters = $this->filters($request);
            abort_unless($this->ready($kind, $filters), 422);
            $records = $this->dailyQuery($filters)->where('e.id', $this->id('enrollment', $reference))
                ->orderByDesc('d.date')->get(['d.*', 'co.class', 'co.section', 'co.subject', 'co.code'])->unique('id');
            abort_if($records->isEmpty(), 404);
            $rows = $records->map(fn ($row) => [
                'Title' => $row->title, 'Description' => $this->base->plain($row->description), 'Date' => $row->date,
                'Class' => $row->class, 'Section' => $row->section, 'Subject' => $this->subject($row),
                'Evaluation date' => $row->evaluation_date, 'Remark' => $this->base->plain($row->remark),
                'Evaluated by' => $this->staffName($row->evaluated_by), '_file' => $row->attachment ? $this->ref('daily', $row->id) : null,
            ])->values()->all();

            return response()->json(['fields' => [], 'headers' => array_keys(collect($rows[0])->except('_file')->all()), 'rows' => $rows]);
        }
        abort_unless(in_array($kind, ['homework-summary', 'homework-evaluation'], true), 404);
        $homework = $this->homeworkDetail($reference);
        $roster = $this->roster($homework);
        $submissions = $this->submissions($homework, $roster);
        $evaluations = $this->evaluations($homework, $roster);
        $mode = $request->validate(['mode' => 'nullable|in:all,submitted,pending'])['mode'] ?? 'all';
        if ($kind === 'homework-summary' && $mode !== 'all') {
            $roster = $roster->filter(fn ($student) => $submissions->has($student->id) === ($mode === 'submitted'));
        }
        $headers = $kind === 'homework-summary'
            ? ['Admission no', 'Student name', 'Class / section', 'Father name', 'Date of birth', 'Gender', 'Mobile number']
            : ['Admission no', 'Student name', 'Status'];
        $custom = $kind === 'homework-summary' ? DB::table('custom_fields')->where('belong_to', 'students')->where('is_active', 1)->where('visible_on_table', 1)->orderBy('weight')->get(['id', 'name']) : collect();
        $values = DB::table('custom_field_values')->whereIn('belong_table_id', $roster->pluck('id'))->whereIn('custom_field_id', $custom->pluck('id'))->get()->groupBy('belong_table_id');
        foreach ($custom as $field) {
            $headers[] = 'Custom: '.$field->name;
        }
        $rows = $roster->map(function ($student) use ($homework, $kind, $evaluations, $custom, $values) {
            $row = ['Admission no' => $student->admission_no, 'Student name' => $this->studentName($student)];
            if ($kind === 'homework-evaluation') {
                return $row + ['Status' => $this->evaluation($evaluations, $student)?->status === 'completed' ? 'Completed' : 'Incomplete'];
            }
            $row += ['Class / section' => $homework->class.' / '.$homework->section, 'Father name' => $student->father_name, 'Date of birth' => $student->dob, 'Gender' => $student->gender, 'Mobile number' => $student->mobileno];
            $saved = $values->get($student->id, collect())->pluck('field_value', 'custom_field_id');
            foreach ($custom as $field) {
                $row['Custom: '.$field->name] = $this->base->plain($saved->get($field->id));
            }

            return $row;
        })->values()->all();

        return response()->json(['fields' => ['Class' => $homework->class, 'Section' => $homework->section, 'Subject' => $this->subject($homework), 'Description' => $this->base->plain($homework->description), 'Created by' => $this->staffName($homework->created_by), 'Evaluated by' => $this->staffName($homework->evaluated_by)], 'headers' => $headers, 'rows' => $rows, 'file' => $homework->document ? $reference : null]);
    }

    public function download(Request $request, string $kind)
    {
        $this->authorizeReport($kind);
        $ref = $request->validate(['ref' => 'required|string'])['ref'];
        if ($kind === 'daily-assignment') {
            $record = $this->dailyQuery($this->filters($request))->where('d.id', $this->id('daily', $ref))->firstOrFail(['d.attachment']);
            $file = $record->attachment;
        } else {
            abort_unless(in_array($kind, ['homework-summary', 'homework-evaluation'], true), 404);
            $file = $this->homeworkDetail($ref)->document;
        }
        abort_unless(is_string($file) && preg_match('~^homework/[A-Za-z0-9_.-]+$~D', $file) && Storage::disk('local')->exists($file), 404, 'Attachment unavailable. Import legacy files first.');

        return Storage::disk('local')->download($file, basename($file));
    }
}
