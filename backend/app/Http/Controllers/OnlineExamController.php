<?php

namespace App\Http\Controllers;

use App\Services\OnlineExamAttemptWorkspace;
use App\Services\OnlineExamWorkspace;
use App\Services\QuestionBankWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OnlineExamController extends Controller
{
    public function __construct(private QuestionBankWorkspace $bank, private OnlineExamWorkspace $exams, private OnlineExamAttemptWorkspace $attempts) {}

    public function questions(Request $r): JsonResponse
    {
        return response()->json($this->bank->index($r));
    }

    public function writeQuestion(Request $r): JsonResponse
    {
        return response()->json($this->bank->write($r, $r->isMethod('DELETE')));
    }

    public function bulkDelete(Request $r): JsonResponse
    {
        return response()->json($this->bank->bulkDelete($r));
    }

    public function import(Request $r): JsonResponse
    {
        return response()->json($this->bank->import($r));
    }

    public function exams(Request $r): JsonResponse
    {
        return response()->json($this->exams->index($r));
    }

    public function writeExam(Request $r): JsonResponse
    {
        return response()->json($this->exams->saveExam($r, $r->isMethod('DELETE')));
    }

    public function examQuestions(Request $r): JsonResponse
    {
        return response()->json($this->exams->questions($r));
    }

    public function writeExamQuestion(Request $r): JsonResponse
    {
        return response()->json($this->exams->saveQuestion($r, $r->isMethod('DELETE')));
    }

    public function assignments(Request $r): JsonResponse
    {
        return response()->json($this->exams->assignments($r));
    }

    public function assign(Request $r): JsonResponse
    {
        return response()->json($this->exams->assign($r));
    }

    public function results(Request $r): JsonResponse
    {
        return response()->json($this->attempts->staffResults($r));
    }

    public function review(Request $r): JsonResponse
    {
        return response()->json($this->attempts->review($r));
    }

    public function grade(Request $r): JsonResponse
    {
        return response()->json($this->attempts->grade($r));
    }

    public function rank(Request $r): JsonResponse
    {
        return response()->json($this->attempts->rank($r));
    }

    public function staffAttachment(Request $r)
    {
        return $this->attempts->attachment($r, true);
    }

    public function portal(): JsonResponse
    {
        return response()->json($this->attempts->portalList());
    }

    public function start(Request $r): JsonResponse
    {
        return response()->json($this->attempts->start($r));
    }

    public function attempt(Request $r): JsonResponse
    {
        return response()->json($this->attempts->portalAttempt($r));
    }

    public function save(Request $r): JsonResponse
    {
        return response()->json($this->attempts->save($r));
    }

    public function submit(Request $r): JsonResponse
    {
        return response()->json($this->attempts->save($r, true));
    }

    public function upload(Request $r): JsonResponse
    {
        return response()->json($this->attempts->upload($r));
    }

    public function attachment(Request $r)
    {
        return $this->attempts->attachment($r);
    }

    public function export(Request $r, string $kind, string $format)
    {
        $data = match ($kind) {
            'questions' => $this->bank->index($r),'exams' => $this->exams->index($r),'results' => $this->attempts->staffResults($r),'paper' => ['rows' => $this->exams->questions($r)['attached']],'assignments' => $this->exams->assignments($r),default => abort(404)
        };
        $rows = array_map(fn ($row) => match ($kind) {
            'questions' => ['Question' => $row['question'], 'Type' => $row['question_type'], 'Level' => $row['level'], 'Options' => implode(' | ', array_map(fn ($k, $v) => $k.': '.$v, array_keys($row['options']), $row['options'])), 'Answer' => is_array($row['correct']) ? implode(', ', $row['correct']) : $row['correct']],
            'exams' => ['Exam' => $row['exam'], 'From' => $row['exam_from'], 'To' => $row['exam_to'], 'Duration' => $row['duration'], 'Candidates' => $row['students'], 'Questions' => $row['questions'], 'Status' => $row['status']],
            'paper' => ['Question' => $row['question'], 'Type' => $row['question_type'], 'Options' => implode(' | ', array_values($row['options'])), 'Marks' => $row['marks'], 'Negative marks' => $row['neg_marks']],
            'assignments' => ['Student' => $row['name'], 'Admission' => $row['admission_no'], 'Class' => $row['class'], 'Section' => $row['section'], 'Assigned' => $row['assigned'] ? 'Yes' : 'No', 'Attempts' => $row['attempted']],
            'results' => ['Student' => $row['name'], 'Admission' => $row['admission_no'], 'Class' => $row['class'], 'Section' => $row['section'], 'Attempts' => $row['used_attempts'], 'Latest score' => $row['history'][0]['score'] ?? 'Pending', 'Rank' => $row['rank'] ?? ''],
        }, $data['rows']);

        return app(ReportExport::class)->download('online-exam-'.$kind, $format, ['rows' => $rows], []);
    }
}
