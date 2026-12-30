<?php

namespace App\Http\Controllers;

use App\Services\StudentCustomFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentCustomFieldsController extends Controller
{
    public function __construct(private StudentCustomFields $fields) {}

    public function options(): JsonResponse
    {
        return response()->json($this->fields->optionsForAdmission());
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->fields->student($id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return response()->json($this->fields->updateStudent($request, $id));
    }

    public function application(int $id): JsonResponse
    {
        return response()->json($this->fields->application($id));
    }

    public function updateApplication(Request $request, int $id): JsonResponse
    {
        return response()->json($this->fields->updateApplication($request, $id));
    }
}
