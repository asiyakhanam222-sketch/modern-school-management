<?php

namespace App\Http\Controllers;

use App\Services\IncomeWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncomeWorkspaceController
{
    public function __construct(private IncomeWorkspace $income) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->income->index($request, false));
    }

    public function search(Request $request): JsonResponse
    {
        return response()->json($this->income->index($request, true));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->income->save($request), 201);
    }

    public function update(Request $request): JsonResponse
    {
        return response()->json($this->income->save($request, $this->income->resolve('income', $request->query('ref'))));
    }

    public function destroy(Request $request): JsonResponse
    {
        return response()->json($this->income->delete($request, $this->income->resolve('income', $request->query('ref'))));
    }

    public function download(Request $request)
    {
        return $this->income->download($this->income->resolve('income', $request->query('ref')));
    }

    public function heads(): JsonResponse
    {
        return response()->json($this->income->heads());
    }

    public function createHead(Request $request): JsonResponse
    {
        return response()->json($this->income->saveHead($request), 201);
    }

    public function updateHead(Request $request): JsonResponse
    {
        return response()->json($this->income->saveHead($request, $this->income->resolve('head', $request->query('ref'))));
    }

    public function deleteHead(Request $request): JsonResponse
    {
        return response()->json($this->income->deleteHead($this->income->resolve('head', $request->query('ref'))));
    }

    public function exportHeads(Request $request, string $format, ReportExport $export)
    {
        return $this->income->exportHeads($request, $format, $export);
    }

    public function export(Request $request, string $mode, string $format, ReportExport $export)
    {
        return $this->income->export($request,$mode === 'search',$format,$export);
    }
}
