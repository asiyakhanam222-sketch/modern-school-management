<?php

namespace App\Http\Controllers;

use App\Services\FeeProcessingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeProcessingController
{
    public function index(Request $request, FeeProcessingService $service, int $enrollment): JsonResponse
    {
        $input = $request->validate(['session' => 'required|integer|min:1']);

        return response()->json($service->details($enrollment, (int) $input['session']));
    }
}
