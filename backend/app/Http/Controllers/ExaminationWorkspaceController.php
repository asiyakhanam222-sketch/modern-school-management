<?php

namespace App\Http\Controllers;

use App\Services\ExamDocuments;
use App\Services\ExaminationWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExaminationWorkspaceController
{
    public function __construct(private ExaminationWorkspace $workspace, private ExamDocuments $documents) {}

    public function export(Request $r, string $key, string $format, ReportExport $export)
    {
        return $this->workspace->export($r, $key, $format, $export);
    }

    public function index(Request $r, string $key): JsonResponse
    {
        return response()->json($this->workspace->recordIndex($r, $key));
    }

    public function store(Request $r, string $key): JsonResponse
    {
        return response()->json($this->workspace->write($r, $key), 201);
    }

    public function update(Request $r, string $key): JsonResponse
    {
        abort_unless($r->query('ref'), 404);

        return response()->json($this->workspace->write($r, $key));
    }

    public function destroy(Request $r, string $key): JsonResponse
    {
        return response()->json($this->workspace->write($r, $key, true));
    }

    public function results(Request $r, string $mode): JsonResponse
    {
        $data = $this->workspace->results($r, $mode);
        if (in_array($mode, ['marksheets', 'admitcards'], true)) {
            $data['templates'] = $this->documents->choices($mode === 'admitcards' ? 'admitcard' : 'marksheet');
        }

        return response()->json($data);
    }

    public function rankReport(Request $request): JsonResponse
    {
        return response()->json($this->workspace->rankReport($request));
    }

    public function exportRankReport(Request $request, string $format, ReportExport $export)
    {
        return $export->download('examination-rank-report', $format, $this->workspace->rankReport($request, true), []);
    }

    public function markEntrySheet(Request $r): JsonResponse
    {
        return response()->json($this->workspace->markEntrySheet($r));
    }

    public function importMarks(Request $r): JsonResponse
    {
        return response()->json($this->workspace->importMarks($r));
    }

    public function rank(Request $r): JsonResponse
    {
        return response()->json($this->workspace->rank($r));
    }

    public function bulkCandidates(Request $r): JsonResponse
    {
        return response()->json($this->workspace->bulkCandidates($r));
    }

    public function bulkMarks(Request $r): JsonResponse
    {
        return response()->json($this->workspace->bulkMarks($r));
    }

    public function connections(Request $r): JsonResponse
    {
        return response()->json($this->workspace->connections($r));
    }

    public function saveConnections(Request $r): JsonResponse
    {
        return response()->json($this->workspace->connections($r, true));
    }

    public function templates(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->documents->index($r, $kind));
    }

    public function storeTemplate(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->documents->save($r, $kind), 201);
    }

    public function updateTemplate(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->documents->save($r, $kind));
    }

    public function deleteTemplate(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->documents->save($r, $kind, true));
    }

    public function previewTemplate(Request $r, string $kind)
    {
        return $this->documents->preview($r, $kind);
    }

    public function print(Request $r,string $kind)
    {
        return $this->documents->print($r,$kind);
    }
}
