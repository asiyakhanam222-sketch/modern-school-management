<?php

namespace App\Http\Controllers;

use App\Http\Requests\CollectPayment;
use App\Services\FeeLedger;
use App\Services\StudentProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentProfileController
{
    public function __construct(private StudentProfileService $profile) {}

    public function show(Request $request, int $student, int $enrollment): JsonResponse
    {
        $input = $request->validate(['session_id' => 'required|integer', 'tab' => 'nullable|in:overview,print,fees,exams,attendance,documents,timeline']);

        return response()->json($this->profile->show($student, $enrollment, (int) $input['session_id'], $input['tab'] ?? 'overview'));
    }

    public function collect(CollectPayment $request, int $student, int $enrollment, FeeLedger $ledger): JsonResponse
    {
        return response()->json($this->profile->collect($student, $enrollment, $request->validated(), $ledger), 201);
    }

    public function store(Request $request, int $student, int $enrollment, string $kind): JsonResponse
    {
        return response()->json($this->profile->save($request, $student, $enrollment, $kind), 201);
    }

    public function update(Request $request, int $student, int $enrollment, string $kind, int $id): JsonResponse
    {
        return response()->json($this->profile->save($request, $student, $enrollment, $kind, $id));
    }

    public function destroy(Request $request, int $student, int $enrollment, string $kind, int $id): JsonResponse
    {
        $input = $request->validate(['session_id' => 'required|integer']);

        return response()->json($this->profile->destroy($student, $enrollment, $kind, $id, (int) $input['session_id']));
    }

    public function download(Request $request, int $student, int $enrollment, string $kind, int $id)
    {
        $input = $request->validate(['session_id' => 'required|integer']);

        return $this->profile->download($student, $enrollment, $kind, $id, (int) $input['session_id']);
    }
}
