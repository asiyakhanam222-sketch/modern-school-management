<?php

namespace App\Http\Controllers;

use App\Services\Lessons\CurriculumWorkspace;
use App\Services\Lessons\LessonScheduleWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LessonPlanController extends Controller
{
    public function __construct(private CurriculumWorkspace $curriculum, private LessonScheduleWorkspace $schedule) {}

    public function list(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->curriculum->listing($r, $kind));
    }

    public function change(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->curriculum->write($r, $kind));
    }

    public function bulk(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->curriculum->bulk($r, $kind));
    }

    public function status(Request $r): JsonResponse
    {
        return response()->json($this->curriculum->status($r));
    }

    public function copy(Request $r): JsonResponse
    {
        return response()->json($this->curriculum->copy($r));
    }

    public function week(Request $r): JsonResponse
    {
        return response()->json($this->schedule->week($r));
    }

    public function choices(Request $r): JsonResponse
    {
        return response()->json($this->schedule->choices($r));
    }

    public function topicChoices(Request $r): JsonResponse
    {
        return response()->json($this->schedule->choices($r, true));
    }

    public function plan(Request $r): JsonResponse
    {
        return response()->json($r->isMethod('GET') ? $this->schedule->detail($r) : $this->schedule->write($r));
    }

    public function download(Request $r)
    {
        return $this->schedule->download($r);
    }

    public function comments(Request $r): JsonResponse
    {
        return response()->json($this->schedule->comments($r));
    }

    public function export(Request $r, string $kind, string $format, ReportExport $export)
    {
        if ($kind === 'week') {
            $week = $this->schedule->week($r);
            $rows = [];
            foreach ($week['days'] as $day) {
                foreach ($day['slots'] as $slot) {
                    $rows[] = ['Date' => $day['date'], 'Class' => $slot['class'], 'Section' => $slot['section'], 'Subject' => $slot['subject'], 'Teacher' => $slot['teacher'], 'Period' => $slot['time_from'].' - '.$slot['time_to'], 'Lesson' => $slot['plan']['lesson'] ?? 'Not planned', 'Topic' => $slot['plan']['topic'] ?? ''];
                }
            }

            return $export->download('lesson-plan-week', $format, ['rows' => $rows], []);
        }
        $d = $this->curriculum->listing($r, $kind);
        $rows = [];
        foreach ($d['rows'] as $l) {
            if ($kind === 'lessons') {
                $rows[] = ['Class' => $l['class'], 'Section' => $l['section'], 'Subject group' => $l['group'], 'Subject' => $l['subject'], 'Lesson' => $l['name'], 'Topics' => $l['topic_count']];
            } else {
                foreach ($l['topics'] as $t) {
                    $rows[] = ['Class' => $l['class'], 'Section' => $l['section'], 'Subject' => $l['subject'], 'Lesson' => $l['name'], 'Topic' => $t['name'], 'Status' => $t['complete'] ? 'Completed' : 'Incomplete', 'Completion date' => $t['complete_date'] ?? ''];
                }
            }
        }

        return $export->download('lesson-plan-'.$kind, $format, ['rows' => $rows], []);
    }
}
