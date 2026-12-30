<?php

namespace App\Http\Controllers;

use App\Services\OfflineBankPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfflineBankPaymentController extends Controller
{
    public function __construct(private OfflineBankPaymentService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->service->index($request));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->service->show($id));
    }

    public function download(int $id)
    {
        return $this->service->download($id);
    }

    public function review(int $id, Request $request): JsonResponse
    {
        return response()->json($this->service->review($id, $request));
    }
}
