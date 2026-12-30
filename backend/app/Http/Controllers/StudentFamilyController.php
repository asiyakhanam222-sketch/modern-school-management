<?php

namespace App\Http\Controllers;

use App\Services\StudentFamilyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentFamilyController extends Controller
{
    public function __construct(private StudentFamilyService $family) {}

    public function candidateOptions(): JsonResponse
    {
        return response()->json($this->family->candidateOptions());
    }

    public function candidates(Request $request): JsonResponse
    {
        return response()->json($this->family->candidates($request));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->family->status($id));
    }

    public function link(int $id, Request $request): JsonResponse
    {
        return response()->json($this->family->link($id, $request));
    }

    public function unlink(int $id, Request $request): JsonResponse
    {
        return response()->json($this->family->unlink($id, $request));
    }

    public function provision(int $id, string $portal, Request $request): JsonResponse
    {
        return response()->json($this->family->provision($id, $portal, $request));
    }
}
