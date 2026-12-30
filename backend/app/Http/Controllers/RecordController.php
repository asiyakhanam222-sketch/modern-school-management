<?php

namespace App\Http\Controllers;

use App\Services\RecordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class RecordController
{
    public function __construct(protected RecordService $service) {}

    public function index(string $key): JsonResponse
    {
        return response()->json($this->service->index($key));
    }

    public function store(Request $request, string $key): JsonResponse
    {
        return response()->json($this->service->write($key, $request->all()), 201);
    }

    public function update(Request $request, string $key, int $id): JsonResponse
    {
        return response()->json($this->service->write($key, $request->all(), $id));
    }

    public function destroy(Request $request, string $key, int $id): JsonResponse
    {
        return response()->json($this->service->write($key, $request->all(), $id, true));
    }
}
