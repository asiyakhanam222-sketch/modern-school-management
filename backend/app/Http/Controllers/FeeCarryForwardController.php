<?php

namespace App\Http\Controllers;

use App\Services\FeeCarryForwardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeCarryForwardController extends Controller
{
    public function __construct(private FeeCarryForwardService $carry) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->carry->preview($request));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->carry->apply($request));
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        return response()->json($this->carry->reverse($request, $id));
    }
}
