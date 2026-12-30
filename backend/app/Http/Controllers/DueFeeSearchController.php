<?php

namespace App\Http\Controllers;

use App\Services\DueFeeSearch;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DueFeeSearchController
{
    public function __construct(private DueFeeSearch $search) {}

    public function options(): JsonResponse
    {
        return response()->json($this->search->options());
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->search->search($request));
    }

    public function export(Request $request, string $format, ReportExport $export)
    {
        return $this->search->export($request, $format, $export);
    }
}
