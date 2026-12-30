<?php

namespace App\Http\Controllers;

use App\Services\StudentLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentLifecycleController extends Controller
{
    public function __construct(private StudentLifecycleService $service) {}

    public function index(Request $request, string $mode): JsonResponse
    {
        return response()->json($this->service->index($request, $mode));
    }

    public function status(Request $request, int $id): JsonResponse
    {
        return response()->json($this->service->status($request, $id));
    }

    public function classes(Request $request, int $id): JsonResponse
    {
        return response()->json($this->service->saveClasses($request, $id));
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        return response()->json($this->service->bulkDelete($request));
    }
}
