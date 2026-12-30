<?php

namespace App\Http\Controllers;

use App\Services\FeeDiscountAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeDiscountAdjustmentController
{
    public function index(Request $request, FeeDiscountAdjustmentService $service, int $enrollment): JsonResponse
    {
        return response()->json($service->index($request, $enrollment));
    }

    public function apply(Request $request, FeeDiscountAdjustmentService $service, int $enrollment, int $deposit, int $invoice): JsonResponse
    {
        return response()->json($service->change($request, $enrollment, $deposit, $invoice, false), 201);
    }

    public function reverse(Request $request, FeeDiscountAdjustmentService $service, int $enrollment, int $deposit, int $invoice): JsonResponse
    {
        return response()->json($service->change($request, $enrollment, $deposit, $invoice, true));
    }
}
