<?php

namespace App\Http\Controllers;

use App\Services\ExpenseWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseWorkspaceController
{
    public function __construct(private ExpenseWorkspace $expense) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->expense->index($request, false));
    }

    public function search(Request $request): JsonResponse
    {
        return response()->json($this->expense->index($request, true));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->expense->save($request), 201);
    }

    public function update(Request $request): JsonResponse
    {
        return response()->json($this->expense->save($request, $this->expense->resolve('expense', $request->query('ref'))));
    }

    public function destroy(Request $request): JsonResponse
    {
        return response()->json($this->expense->delete($request, $this->expense->resolve('expense', $request->query('ref'))));
    }

    public function download(Request $request)
    {
        return $this->expense->download($this->expense->resolve('expense', $request->query('ref')));
    }

    public function heads(Request $request): JsonResponse
    {
        return response()->json($this->expense->heads($request));
    }

    public function createHead(Request $request): JsonResponse
    {
        return response()->json($this->expense->saveHead($request), 201);
    }

    public function updateHead(Request $request): JsonResponse
    {
        return response()->json($this->expense->saveHead($request, $this->expense->resolve('expense-head', $request->query('ref'))));
    }

    public function deleteHead(Request $request): JsonResponse
    {
        return response()->json($this->expense->deleteHead($this->expense->resolve('expense-head', $request->query('ref'))));
    }

    public function exportHeads(Request $request, string $format, ReportExport $export)
    {
        return $this->expense->exportHeads($request, $format, $export);
    }

    public function export(Request $request, string $mode, string $format, ReportExport $export)
    {
        return $this->expense->export($request,$mode === 'search',$format,$export);
    }
}
