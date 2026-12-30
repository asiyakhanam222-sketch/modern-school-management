<?php

namespace App\Http\Controllers;

use App\Services\StudentCampusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentCampusController extends Controller
{
    public function __construct(private StudentCampusService $campus) {}

    public function options(): JsonResponse
    {
        return response()->json($this->campus->options());
    }

    public function show(int $student, int $enrollment): JsonResponse
    {
        return response()->json($this->campus->show($student, $enrollment));
    }

    public function update(Request $request, int $student, int $enrollment): JsonResponse
    {
        return response()->json($this->campus->update($request, $student, $enrollment));
    }
}
