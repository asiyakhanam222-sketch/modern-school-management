<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRange;
use App\Services\CashReport;
use App\Services\ExaminationService;
use App\Services\FeeLedger;
use App\Services\ReportExport;
use App\Services\SchoolReports;
use Illuminate\Http\JsonResponse;

class ReportController
{
    public function index(ReportRange $request, string $page, SchoolReports $reports): JsonResponse
    {
        return response()->json($reports->read($page, $request->validated()));
    }

    public function export(ReportRange $request, string $area, string $page, string $format, ReportExport $export)
    {
        $range = $request->validated();
        $data = match ($area.'/'.$page) {
            'finance/collections','finance/dues' => app(FeeLedger::class)->read($page, $range),
            'finance/balance','finance/income-report','finance/expense-report' => app(CashReport::class)->read($page, $range),
            'exams/results' => app(ExaminationService::class)->results($page),
            default => $area === 'reports' ? app(SchoolReports::class)->read($page, $range) : abort(404),
        };

        return $export->download($area.'-'.$page, $format, $data, $range);
    }
}
