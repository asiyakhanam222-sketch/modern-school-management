<?php

namespace App\Http\Controllers;

use App\Services\Lessons\LessonBase;
use App\Services\ReportExport;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class LessonReportController extends Controller
{
    public function __construct(private LessonBase $base) {}

    private function authorize(string $kind): void
    {
        $this->base->staff(match ($kind) {
            'syllabus-status' => 'syllabus_status_report.view',
            'subject-lesson' => 'subject_lesson_plan_report.view',
            default => abort(404),
        });
    }

    private function plans(): Builder
    {
        $session = $this->base->current();

        return $this->base->topicQuery($session)
            ->join('subject_syllabus as plan', 'plan.topic_id', '=', 't.id')
            ->leftJoin('staff as teacher', 'teacher.id', '=', 'plan.created_for')
            ->where('plan.session_id', $session)
            ->when($this->base->ctx->teacher(), fn ($query) => $query->where('plan.created_for', request()->user()->staff_id));
    }

    private function options(): array
    {
        $options = ['class' => [], 'section' => [], 'group' => [], 'course' => []];
        foreach ($this->base->info($this->base->current())['courses'] as $course) {
            $options['class'][] = ['ref' => $course['class_ref'], 'name' => $course['class']];
            $options['section'][] = ['ref' => $course['section_ref'], 'name' => $course['section'], 'class_ref' => $course['class_ref']];
            $options['group'][] = ['ref' => $course['group_ref'], 'name' => $course['group'], 'class_ref' => $course['class_ref'], 'section_ref' => $course['section_ref']];
            $options['course'][] = ['ref' => $course['course_ref'], 'name' => $course['subject'], 'class_ref' => $course['class_ref'], 'section_ref' => $course['section_ref'], 'group_ref' => $course['group_ref']];
        }

        return $options;
    }

    private function read(Request $request, string $kind, bool $export = false): array
    {
        $this->authorize($kind);
        $filters = $request->validate([
            'class' => 'nullable|string|max:1024',
            'section' => 'nullable|string|max:1024',
            'group' => 'nullable|string|max:1024',
            'course' => 'nullable|string|max:1024',
            'q' => 'nullable|string|max:150',
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $syllabus = $kind === 'syllabus-status';
        $ready = ! empty($filters['class']) && ! empty($filters['section']) && ! empty($filters['group']) && ($syllabus || ! empty($filters['course']));
        $rows = [];
        $summary = [];
        $total = 0;
        $page = 1;
        $last = 1;

        if ($ready) {
            $session = $this->base->current();
            $query = $syllabus
                ? $this->base->lessonQuery($session)->leftJoin('topic as t', fn ($join) => $join->on('t.lesson_id', '=', 'l.id')->where('t.session_id', $session))
                : $this->plans();
            foreach (['class' => 'class_id', 'section' => 'section_id', 'group' => 'group_id', 'course' => 'course_id'] as $key => $column) {
                if (! empty($filters[$key])) {
                    $query->where('scope.'.$column, $this->base->resolve($key, $filters[$key]));
                }
            }
            if (! empty($filters['q'])) {
                $pattern = '%'.$filters['q'].'%';
                $query->where(fn ($filter) => $filter->where('scope.subject', 'like', $pattern)->orWhere('l.name', 'like', $pattern)->orWhere('t.name', 'like', $pattern));
            }
            $lessonProgress = collect();
            if ($syllabus) {
                $subjectProgress = (clone $query)->select('scope.course_id')
                    ->selectRaw('count(t.id) as topics, sum(case when t.status = 1 then 1 else 0 end) as completed')
                    ->groupBy('scope.course_id')->get()->keyBy('course_id');
                $courses = $this->base->courses($session)
                    ->where('p.class_id', $this->base->resolve('class', $filters['class']))
                    ->where('p.section_id', $this->base->resolve('section', $filters['section']))
                    ->where('g.id', $this->base->resolve('group', $filters['group']))
                    ->get();
                $summary = $courses->map(function ($course) use ($subjectProgress) {
                    $count = $subjectProgress->get($course->course_id);
                    $total = $count?->topics ?? 0;
                    $completed = $count?->completed ?? 0;

                    return [
                        'name' => $course->subject.($course->code ? ' · '.$course->code : ''),
                        'value' => $total ? round(100 * $completed / $total, 1) : 0,
                        'description' => $completed.' / '.$total.' topics completed',
                    ];
                })->all();
                $lessonProgress = (clone $query)->select('l.id')
                    ->selectRaw('count(t.id) as topics, sum(case when t.status = 1 then 1 else 0 end) as completed')
                    ->groupBy('l.id')->get()->keyBy('id');
            }
            $total = (clone $query)->count();
            $last = max(1, (int) ceil($total / 25));
            $page = min($last, $filters['page'] ?? 1);
            abort_if($export && $total > 5000, 422, 'Narrow your criteria before exporting more than 5,000 rows.');
            if (! $export) {
                $query->forPage($page, 25);
            }
            if ($syllabus) {
                $rows = $query->orderBy('scope.subject')->orderBy('l.id')->orderBy('t.id')
                    ->get(['scope.subject', 'l.id as lesson_id', 'l.name as lesson', 't.name as topic', 't.status', 't.complete_date'])
                    ->map(fn ($item) => [
                        'Subject' => $item->subject,
                        'Lesson' => $this->base->plain($item->lesson),
                        'Topic' => $this->base->plain($item->topic),
                        'Lesson completion' => ($lessonProgress->get($item->lesson_id)?->topics ?? 0) ? round(100 * $lessonProgress->get($item->lesson_id)->completed / $lessonProgress->get($item->lesson_id)->topics, 1).'%' : 'No topics',
                        'Status' => $item->topic === null ? 'No topics' : ($item->status ? 'Completed' : 'Incomplete'),
                        'Completion date' => $item->status && $item->complete_date !== '0000-00-00' ? $item->complete_date : null,
                    ])->all();
            } else {
                $rows = $query->orderByDesc('plan.date')->orderBy('plan.time_from')->orderBy('plan.id')
                    ->get(['plan.id', 'teacher.name', 'teacher.surname', 'l.name as lesson', 't.name as topic', 'plan.sub_topic', 'plan.date', 'plan.time_from', 'plan.time_to'])
                    ->map(fn ($item) => [
                        'Teacher' => trim(($item->name ?? '').' '.($item->surname ?? '')),
                        'Lesson' => $this->base->plain($item->lesson),
                        'Topic' => $this->base->plain($item->topic),
                        'Sub topic' => $this->base->plain($item->sub_topic),
                        'Date' => $item->date,
                        'Time from' => $this->base->time($item->time_from),
                        'Time to' => $this->base->time($item->time_to),
                    ] + ($export ? [] : ['_ref' => $this->base->ref('plan', $item->id)]))->all();
            }
        }
        abort_if($export && ! $ready, 422, 'Select the required report criteria.');

        return ['rows' => $rows, 'summary' => $summary, 'options' => $this->options(), 'total' => $total, 'page' => $page, 'last_page' => $last, 'school' => DB::table('sch_settings')->first(['name', 'currency']), 'totals' => ['Records' => $total]];
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->read($request, $kind));
    }

    public function export(Request $request, string $kind, string $format, ReportExport $export)
    {
        return $export->download($kind.'-report', $format, $this->read($request, $kind, true), []);
    }

    private function plan(Request $request): object
    {
        $this->authorize('subject-lesson');

        return $this->plans()->where('plan.id', $this->base->resolve('plan', $request->query('ref')))
            ->firstOrFail(['plan.*', 'l.name as lesson', 't.name as topic', 'teacher.name', 'teacher.surname', 'scope.class', 'scope.section', 'scope.subject']);
    }

    public function detail(Request $request): JsonResponse
    {
        $plan = $this->plan($request);
        $fields = ['sub_topic', 'teaching_method', 'general_objectives', 'previous_knowledge', 'comprehensive_questions', 'presentation'];
        $detail = ['Teacher' => trim(($plan->name ?? '').' '.($plan->surname ?? '')), 'Class' => $plan->class, 'Section' => $plan->section, 'Subject' => $plan->subject, 'Lesson' => $this->base->plain($plan->lesson), 'Topic' => $this->base->plain($plan->topic), 'Date' => $plan->date];
        foreach ($fields as $field) {
            $detail[ucfirst(str_replace('_', ' ', $field))] = $this->base->plain($plan->$field);
        }
        $url = $plan->lacture_youtube_url;
        $host = strtolower((string) parse_url($url ?? '', PHP_URL_HOST));
        $video = filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https' && in_array($host, ['youtube.com', 'www.youtube.com', 'youtu.be'], true) ? $url : null;

        return response()->json(['fields' => $detail, 'video_url' => $video, 'attachment' => (bool) $plan->attachment, 'lecture_video' => (bool) $plan->lacture_video]);
    }

    public function download(Request $request)
    {
        $plan = $this->plan($request);
        $kind = $request->validate(['kind' => 'required|in:attachment,lacture_video'])['kind'];
        $path = $plan->$kind;
        abort_unless(is_string($path) && str_starts_with($path, 'lesson-plan/'.$kind.'/') && Storage::disk('local')->exists($path), 404, 'File unavailable.');

        return Storage::disk('local')->download($path, preg_replace('/^[a-f0-9]{32}-/', '', basename($path)));
    }
}
