<?php

namespace App\Http\Controllers;

use App\Services\FeeReminderDispatch;
use App\Services\FeeReminderService;
use App\Services\StudentRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeReminderController extends Controller
{
    public function __construct(private FeeReminderService $reminders) {}

    public function index(): JsonResponse
    {
        return response()->json($this->reminders->index());
    }

    public function initialize(): JsonResponse
    {
        return response()->json($this->reminders->initialize());
    }

    public function update(Request $request): JsonResponse
    {
        return response()->json($this->reminders->update($request));
    }

    public function preview(Request $request): JsonResponse
    {
        return response()->json($this->reminders->preview($request));
    }

    public function automation(FeeReminderDispatch $dispatch, StudentRegister $register): JsonResponse
    {
        return response()->json($dispatch->settings($register));
    }

    public function configureAutomation(Request $request, FeeReminderDispatch $dispatch, StudentRegister $register): JsonResponse
    {
        $input = $request->validate(['enabled' => 'required|boolean', 'revision' => 'required|string|size:64', 'confirmed' => 'required|accepted']);

        return response()->json($dispatch->configure($register, $input));
    }
}
