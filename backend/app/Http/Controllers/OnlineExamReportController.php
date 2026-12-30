<?php

namespace App\Http\Controllers;

use App\Services\OnlineExamBase;
use App\Services\ReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OnlineExamReportController extends Controller
{
    private const GRANTS = [
        'online-result' => 'online_exam_wise_report.view',
        'online-exams' => 'online_exams_report.view',
        'online-attempt' => 'online_exams_attempt_report.view',
        'online-rank' => 'online_exams_rank_report.view',
    ];

    private const PERIODS = [
        'today' => 'Today', 'this_week' => 'This week', 'last_week' => 'Last week',
        'this_month' => 'This month', 'last_month' => 'Last month', 'last_3_month' => 'Last 3 months',
        'last_6_month' => 'Last 6 months', 'last_12_month' => 'Last 12 months',
        'this_year' => 'This year', 'last_year' => 'Last year', 'period' => 'Custom period',
    ];

    public function __construct(private OnlineExamBase $base) {}

    private function grant(string $kind): void
    {
        abort_unless(isset(self::GRANTS[$kind]), 404);
        $this->base->authorize(self::GRANTS[$kind]);
    }

    private function exams()
    {
        return DB::table('onlineexam as exam')->where('exam.session_id', $this->base->register->context->required())
            ->when($this->base->restricted(), fn ($query) => $query->whereExists(
                fn ($scope) => $scope->selectRaw('1')->from('onlineexam_students as registration')
                    ->whereColumn('registration.onlineexam_id', 'exam.id')
                    ->whereIn('registration.student_session_id', $this->base->register->sessionRecords()->select('e.id'))
            ));
    }

    private function registrations()
    {
        return $this->exams()->join('onlineexam_students as registration', 'registration.onlineexam_id', '=', 'exam.id')
            ->join('student_session as enrollment', 'enrollment.id', '=', 'registration.student_session_id')
            ->join('students as student', 'student.id', '=', 'enrollment.student_id')
            ->join('classes as class', 'class.id', '=', 'enrollment.class_id')
            ->join('sections as section', 'section.id', '=', 'enrollment.section_id')
            ->whereIn('registration.student_session_id', $this->base->register->sessionRecords()->select('e.id'));
    }

    private function options(): array
    {
        return [
            'exam' => $this->exams()->orderBy('exam.exam')->get(['exam.id', 'exam.exam'])->map(fn ($exam) => ['ref' => $this->base->ref('exam', $exam->id), 'name' => $exam->exam])->all(),
            'class' => $this->base->classes(),
            'section' => array_map(fn ($pair) => ['ref' => $pair['section_ref'], 'name' => $pair['section'], 'class_ref' => $pair['class_ref']], $this->base->pairs()),
            'search_type' => collect(self::PERIODS)->map(fn ($name, $ref) => ['ref' => $ref, 'name' => $name])->values()->all(),
            'date_type' => [['ref' => 'exam_from_date', 'name' => 'Exam from date'], ['ref' => 'exam_to_date', 'name' => 'Exam to date']],
        ];
    }

    private function dateRange(array $filters): array
    {
        $today = CarbonImmutable::now($this->base->zone());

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

    // Legacy installations retain one result per question without immutable attempt snapshots.
    // Report only the stored result; do not invent previous attempts or alter their records.
    private function legacyQuestions(array $ids)
    {
        if (! $ids) {
            return collect();
        }

        return DB::table('onlineexam_students as registration')
            ->join('onlineexam_questions as link', 'link.onlineexam_id', '=', 'registration.onlineexam_id')
            ->join('questions as question', 'question.id', '=', 'link.question_id')
            ->leftJoin('onlineexam_student_results as result', fn ($join) => $join->on('result.onlineexam_student_id', '=', 'registration.id')->on('result.onlineexam_question_id', '=', 'link.id'))
            ->whereIn('registration.id', $ids)
            ->orderBy('link.id')
            ->get(['registration.id as registration_id', 'question.question', 'question.question_type', 'question.correct', 'link.marks as maximum', 'link.neg_marks', 'result.select_option', 'result.marks', 'result.remark', 'result.attachment_name', 'result.id as result_id'])
            ->groupBy('registration_id');
    }

    private function legacyStatistics(object $registration, $questions): ?array
    {
        if (! $registration->is_attempted || ! $questions->contains(fn ($question) => $question->result_id !== null)) {
            return null;
        }
        $correct = $wrong = $unanswered = $descriptive = 0;
        $maximum = $negative = $score = 0.0;
        foreach ($questions as $question) {
            $maximum += (float) $question->maximum;
            $descriptive += (int) ($question->question_type === 'descriptive');
            $answer = $question->select_option;
            if ($answer === null || $answer === '' || $answer === '[]') {
                if (! $question->attachment_name) {
                    $unanswered++;
                }
            } elseif ($question->question_type !== 'descriptive') {
                $expected = $question->correct;
                if ($question->question_type === 'multichoice') {
                    $a = json_decode($answer, true) ?: [];
                    $b = json_decode($expected, true) ?: [];
                    sort($a);
                    sort($b);
                    $matches = $a === $b;
                } else {
                    $matches = $answer === $expected;
                }
                if ($matches) {
                    $correct++;
                } else {
                    $wrong++;
                }
            }
            $mark = (float) ($question->marks ?? 0);
            $score += $mark;
            if ($mark < 0) {
                $negative += abs($mark);
            }
        }

        return ['Total questions' => $questions->count(), 'Descriptive' => $descriptive, 'Correct answers' => $correct, 'Wrong answers' => $wrong, 'Not attempted' => $unanswered, 'Exam marks' => $maximum, 'Negative marks' => $negative, 'Scored marks' => max(0, $score), 'Score (%)' => $maximum > 0 ? round(100 * max(0, $score) / $maximum, 2) : null];
    }

    private function statistics(object $registration, $states): array
    {
        // Match the existing rank generator: the best fully graded attempt determines rank.
        $attempt = $states->where('status', 'graded')->sortByDesc('score')->first() ?? $states->whereNotNull('submitted_at')->first();
        if (! $attempt) {
            return ['Total questions' => null, 'Descriptive' => null, 'Correct answers' => null, 'Wrong answers' => null, 'Not attempted' => null, 'Exam marks' => null, 'Negative marks' => null, 'Scored marks' => null, 'Score (%)' => null];
        }
        $snapshot = json_decode($attempt->snapshot, true, 512, JSON_THROW_ON_ERROR);
        $answers = json_decode($attempt->answers, true, 512, JSON_THROW_ON_ERROR);
        $correct = $wrong = $unanswered = $descriptive = 0;
        $negative = 0.0;
        foreach ($snapshot as $question) {
            $entry = $answers[$question['link']] ?? [];
            $answer = $entry['answer'] ?? null;
            $score = $entry['score'] ?? null;
            if ($question['question_type'] === 'descriptive') {
                $descriptive++;
            }
            if ($answer === null || $answer === [] || $answer === '') {
                if (empty($entry['path'])) {
                    $unanswered++;
                }
            } elseif ($question['question_type'] !== 'descriptive') {
                $expected = $question['correct'];
                if (is_array($expected)) {
                    sort($expected);
                }
                if ($expected === $answer) {
                    $correct++;
                } else {
                    $wrong++;
                }
            }
            if ($score !== null && $score < 0) {
                $negative += abs($score);
            }
        }

        return ['Total questions' => count($snapshot), 'Descriptive' => $descriptive, 'Correct answers' => $correct, 'Wrong answers' => $wrong, 'Not attempted' => $unanswered, 'Exam marks' => (float) $attempt->total, 'Negative marks' => $negative, 'Scored marks' => $attempt->score === null ? null : (float) $attempt->score, 'Score (%)' => $attempt->score !== null && $attempt->total > 0 ? round(100 * $attempt->score / $attempt->total, 2) : null];
    }

    private function read(Request $request, string $kind, bool $export = false): array
    {
        $this->grant($kind);
        $filters = $request->validate([
            'exam' => 'nullable|string|max:1024', 'class' => 'nullable|string|max:1024', 'section' => 'nullable|string|max:1024',
            'search_type' => 'nullable|in:'.implode(',', array_keys(self::PERIODS)),
            'date_type' => 'nullable|in:exam_from_date,exam_to_date',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'q' => 'nullable|string|max:150', 'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $studentReport = $kind !== 'online-exams';
        $examRequired = in_array($kind, ['online-result', 'online-rank'], true);
        $ready = ! $examRequired || (! empty($filters['exam']) && ($kind === 'online-rank' || (! empty($filters['class']) && ! empty($filters['section']))));
        $rows = [];
        $total = 0;
        $page = 1;
        $last = 1;
        if ($ready) {
            $query = $studentReport ? $this->registrations() : $this->exams();
            if (! empty($filters['exam'])) {
                $query->where('exam.id', $this->base->resolve('exam', $filters['exam']));
            }
            if ($studentReport) {
                foreach (['class' => 'class_id', 'section' => 'section_id'] as $key => $field) {
                    if (! empty($filters[$key])) {
                        $query->where('enrollment.'.$field, $this->base->resolve($key, $filters[$key]));
                    }
                }
            }
            if (! $examRequired) {
                [$from,$to] = $this->dateRange($filters);
                $column = match ($filters['date_type'] ?? '') {
                    'exam_from_date' => 'exam.exam_from', 'exam_to_date' => 'exam.exam_to', default => 'exam.created_at',
                };
                if ($from) {
                    $query->whereDate($column, '>=', $from instanceof CarbonImmutable ? $from->toDateString() : $from);
                }
                if ($to) {
                    $query->whereDate($column, '<=', $to instanceof CarbonImmutable ? $to->toDateString() : $to);
                }
            }
            if (! empty($filters['q'])) {
                $search = '%'.$filters['q'].'%';
                $query->where(function ($where) use ($studentReport, $search) {
                    $where->where('exam.exam', 'like', $search);
                    if ($studentReport) {
                        $where->orWhere('student.admission_no', 'like', $search)->orWhere('student.firstname', 'like', $search)->orWhere('student.lastname', 'like', $search);
                    }
                });
            }
            if ($kind === 'online-attempt') {
                $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('onlineexam_attempts as attempt')->whereColumn('attempt.onlineexam_student_id', 'registration.id'));
            }
            $total = (clone $query)->count();
            $last = max(1, (int) ceil($total / 25));
            $page = min($last, $filters['page'] ?? 1);
            abort_if($export && $total > 5000, 422, 'Narrow filters before exporting more than 5,000 records.');
            if (! $export) {
                $query->forPage($page, 25);
            }
            if ($kind === 'online-rank') {
                $query->orderByRaw('case when registration.rank is null or registration.rank = 0 then 1 else 0 end')->orderBy('registration.rank');
            }
            $query->orderByDesc('exam.exam_from')->orderByDesc('exam.id');
            if ($studentReport) {
                $records = $query->orderBy('registration.id')->get(['exam.*', 'registration.id as registration_id', 'registration.rank', 'registration.is_attempted', 'student.admission_no', 'student.firstname', 'student.lastname', 'student.father_name', 'class.class', 'section.section']);
                $ids = $records->pluck('registration_id');
                $counts = DB::table('onlineexam_attempts')->whereIn('onlineexam_student_id', $ids)->selectRaw('onlineexam_student_id,count(*) as total')->groupBy('onlineexam_student_id')->pluck('total', 'onlineexam_student_id');
                $states = DB::table('onlineexam_attempt_states')->whereIn('registration_id', $ids)->orderByDesc('id')->get()->groupBy('registration_id');
                $legacy = $kind === 'online-rank' ? $this->legacyQuestions($ids->reject(fn ($id) => $states->has($id))->all()) : collect();
                foreach ($records as $record) {
                    $attempts = (int) ($counts[$record->registration_id] ?? 0);
                    $identity = ['Admission no' => $record->admission_no, 'Student' => trim($record->firstname.' '.$record->lastname), 'Class' => $record->class, 'Section' => $record->section];
                    $dates = ['Exam' => $record->exam, 'Exam from' => $record->exam_from, 'Exam to' => $record->exam_to, 'Duration' => $record->duration, 'Exam published' => $record->is_active ? 'Yes' : 'No', 'Result published' => $record->publish_result ? 'Yes' : 'No'];
                    if ($kind === 'online-attempt') {
                        $rows[] = $identity + $dates + ['Attempts' => $attempts];
                    } elseif ($kind === 'online-result') {
                        $rows[] = $identity + ['Total attempts' => $attempts, 'Remaining attempts' => max(0, $record->attempt - $attempts), 'Exam submitted' => $record->is_attempted ? 'Yes' : 'No'] + ($export ? [] : ['_ref' => $this->base->ref('report-registration', $record->registration_id)]);
                    } else {
                        $rows[] = ['Rank' => $record->is_rank_generated ? $record->rank : null] + $identity + ['Father name' => $record->father_name, 'Exam submitted' => $record->is_attempted ? 'Yes' : 'No'] + ($this->legacyStatistics($record, $legacy->get($record->registration_id, collect())) ?? $this->statistics($record, $states->get($record->registration_id, collect())));
                    }
                }
            } else {
                $records = $query->select('exam.*')
                    ->selectSub(DB::table('onlineexam_students as a')->selectRaw('count(*)')->whereColumn('a.onlineexam_id', 'exam.id')->whereIn('a.student_session_id', $this->base->register->sessionRecords()->select('e.id')), 'students')
                    ->selectSub(DB::table('onlineexam_questions as question')->selectRaw('count(*)')->whereColumn('question.onlineexam_id', 'exam.id'), 'questions')->get();
                foreach ($records as $record) {
                    $rows[] = ['Exam' => $record->exam, 'Attempt' => $record->attempt, 'Exam from' => $record->exam_from, 'Exam to' => $record->exam_to, 'Duration' => $record->duration, 'Total students' => $record->students, 'Questions' => $record->questions, 'Exam published' => $record->is_active ? 'Yes' : 'No', 'Result published' => $record->publish_result ? 'Yes' : 'No'];
                }
            }
        }
        abort_if($export && ! $ready, 422, 'Select the required examination criteria.');

        return ['rows' => $rows, 'options' => $this->options(), 'total' => $total, 'page' => $page, 'last_page' => $last, 'totals' => ['Records' => $total], 'school' => DB::table('sch_settings')->first(['name', 'currency'])];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->read($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->read($request, $kind, true), []);
    }

    public function detail(Request $request): JsonResponse
    {
        $this->grant('online-result');
        $registration = $this->registrations()->where('registration.id', $this->base->resolve('report-registration', $request->query('ref')))
            ->firstOrFail(['registration.id', 'registration.is_attempted', 'student.admission_no', 'student.firstname', 'student.lastname', 'exam.exam']);
        $attempts = DB::table('onlineexam_attempt_states')->where('registration_id', $registration->id)->orderByDesc('id')->get();
        $history = $attempts->map(function ($attempt) {
            $questions = [];
            // Never expose answer keys or unfinished responses in reports.
            if ($attempt->submitted_at) {
                $snapshot = json_decode($attempt->snapshot, true, 512, JSON_THROW_ON_ERROR);
                $answers = json_decode($attempt->answers, true, 512, JSON_THROW_ON_ERROR);
                foreach ($snapshot as $question) {
                    $answer = $answers[$question['link']] ?? [];
                    $selected = $answer['answer'] ?? null;
                    $format = fn ($value) => is_array($value) ? implode(', ', $value) : (string) ($value ?? '');
                    $questions[] = ['Question' => $this->base->plain($question['question']), 'Type' => $question['question_type'], 'Answer' => $format($selected), 'Correct answer' => $format($question['correct']), 'Maximum' => $question['marks'], 'Marks' => $answer['score'] ?? null, 'Remark' => $this->base->plain($answer['remark'] ?? '')];
                }
            }

            return ['status' => $attempt->status, 'submitted_at' => $attempt->submitted_at, 'score' => $attempt->score, 'total' => $attempt->total, 'questions' => $questions];
        })->all();
        if (! $history && $registration->is_attempted) {
            $legacy = $this->legacyQuestions([$registration->id])->get($registration->id, collect());
            $stats = $this->legacyStatistics($registration, $legacy);
            if ($stats) {
                $history[] = ['status' => 'Imported legacy result', 'submitted_at' => null, 'score' => $stats['Scored marks'], 'total' => $stats['Exam marks'], 'questions' => $legacy->map(fn ($question) => ['Question' => $this->base->plain($question->question), 'Type' => $question->question_type, 'Answer' => $this->base->plain($question->select_option), 'Correct answer' => $this->base->plain($question->correct), 'Maximum' => $question->maximum, 'Marks' => $question->marks, 'Remark' => $this->base->plain($question->remark)])->all()];
            }
        }

return response()->json(['student' => trim($registration->firstname.' '.$registration->lastname), 'admission' => $registration->admission_no, 'exam' => $registration->exam, 'attempts' => $history]);
    }
}
