<?php

namespace App\Http\Controllers;

use App\Services\FeeBulkAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeBulkAssignmentController extends Controller
{
    public function __construct(private FeeBulkAssignmentService $service) {}

    public function index(Request $request, string $kind, int $id): JsonResponse
    {
        return response()->json($this->service->index($request, $kind, $id));
    }

    public function update(Request $request, string $kind, int $id): JsonResponse
    {
        return response()->json($this->service->save($request, $kind, $id));
    }
}
