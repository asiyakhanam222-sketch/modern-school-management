<?php

namespace App\Http\Controllers;

use App\Services\FinanceCollectionDetail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceCollectionDetailController
{
    public function __construct(private FinanceCollectionDetail $detail) {}

    public function students(Request $request): JsonResponse
    {
        return response()->json($this->detail->students($request));
    }

    public function student(Request $request, int $enrollment): JsonResponse
    {
        return response()->json($this->detail->detail($request, $enrollment));
    }

    public function collect(Request $request, int $enrollment): JsonResponse
    {
        return response()->json($this->detail->collect($request, $enrollment), 201);
    }

    public function receipts(Request $request): JsonResponse
    {
        return response()->json($this->detail->receipts($request));
    }
}
