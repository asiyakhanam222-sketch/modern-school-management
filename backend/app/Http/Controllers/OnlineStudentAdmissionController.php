<?php

namespace App\Http\Controllers;

use App\Services\OnlineStudentAdmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OnlineStudentAdmissionController extends Controller
{
    public function __construct(private OnlineStudentAdmissionService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->service->index($request));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->service->show($id));
    }

    public function attachment(int $id, string $kind)
    {
        return $this->service->attachment($id, $kind);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json($this->service->update($request, $id));
    }

    public function enroll(Request $request, int $id): JsonResponse
    {
        return response()->json($this->service->enroll($request, $id), 201);
    }

    public function destroy(int $id): JsonResponse
    {
        return response()->json($this->service->delete($id));
    }
}
