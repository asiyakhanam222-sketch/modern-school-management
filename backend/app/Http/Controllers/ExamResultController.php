<?php

namespace App\Http\Controllers;

use App\Services\ExaminationService;
use Illuminate\Http\JsonResponse;

class ExamResultController
{
    public function index(string $page, ExaminationService $service): JsonResponse
    {
        return response()->json($service->results($page));
    }
}
