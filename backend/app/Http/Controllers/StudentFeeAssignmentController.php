<?php

namespace App\Http\Controllers;

use App\Services\StudentFeeAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentFeeAssignmentController extends Controller
{
    public function __construct(private StudentFeeAssignmentService $service) {}

    public function options(Request $request): JsonResponse
    {
        $session = $request->validate(['session_id' => 'required|integer|min:1'])['session_id'];

        return response()->json($this->service->admissionOptions((int) $session));
    }

    public function show(Request $request, int $student, int $enrollment): JsonResponse
    {
        $session = $request->validate(['session_id' => 'required|integer|min:1'])['session_id'];

        return response()->json($this->service->profile($student, $enrollment, (int) $session));
    }

    public function update(Request $request, int $student, int $enrollment): JsonResponse
    {
        return response()->json($this->service->update($request, $student, $enrollment));
    }
}
