<?php

namespace App\Http\Controllers;

use App\Services\AttendanceWorkspace;
use App\Services\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController
{
    public function __construct(private AttendanceWorkspace $workspace) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->workspace->index($r));
    }

    public function save(Request $r): JsonResponse
    {
        return response()->json($this->workspace->save($r));
    }

    public function bulk(Request $r): JsonResponse
    {
        return response()->json($this->workspace->save($r, true));
    }

    public function byDate(Request $r): JsonResponse
    {
        return response()->json($this->workspace->index($r, true));
    }

    public function exportDate(Request $r, string $format, ReportExport $export)
    {
        return $this->workspace->exportAttendance($r, $format, $export);
    }

    public function leaves(Request $r): JsonResponse
    {
        return response()->json($this->workspace->leaves($r));
    }

    public function addLeave(Request $r): JsonResponse
    {
        return response()->json($this->workspace->saveLeave($r), 201);
    }

    public function updateLeave(Request $r): JsonResponse
    {
        return response()->json($this->workspace->saveLeave($r));
    }

    public function deleteLeave(Request $r): JsonResponse
    {
        return response()->json($this->workspace->saveLeave($r, true));
    }

    public function attachment(Request $r)
    {
        return $this->workspace->attachment($r);
    }

    public function exportLeave(Request $r, string $format, ReportExport $export)
    {
        return $this->workspace->exportLeave($r, $format, $export);
    }
}
