<?php

namespace App\Http\Controllers\Academics;

use App\Services\Academics\AcademicContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionContextController
{
    public function show(AcademicContext $ctx): JsonResponse
    {
        return response()->json($this->showData($ctx));
    }

    public function showData(AcademicContext $ctx)
    {
        return $ctx->summary();
    }

    public function select(Request $request, AcademicContext $ctx): JsonResponse
    {
        return response()->json($this->selectData($request, $ctx));
    }

    public function selectData(Request $request, AcademicContext $ctx)
    {
        abort_unless($ctx->policy->user()['portal'] === 'staff' && $ctx->policy->has('quick_session_change.view'), 403);
        $data = $request->validate(['session_id' => 'present|nullable|integer|exists:academic_sessions,id']);
        $request->session()->put('academic_session', $data['session_id'] ? (int) $data['session_id'] : null);

        return $ctx->summary();
    }

    public function activate(AcademicContext $ctx, int $id): JsonResponse
    {
        return response()->json($this->activateData($ctx, $id));
    }

    public function activateData(AcademicContext $ctx, int $id)
    {
        $ctx->policy->require('sessions', 'edit');
        DB::transaction(function () use ($ctx, $id) {
            $ctx->lock();
            DB::table('academic_sessions')->where('id', $id)->firstOrFail();
            DB::table('academic_sessions')->where('is_active', 'yes')->update(['is_active' => 'no']);
            DB::table('academic_sessions')->where('id', $id)->update(['is_active' => 'yes']);
            $school = DB::table('sch_settings')->orderBy('id')->value('id');
            if ($school) {
                DB::table('sch_settings')->where('id', $school)->update(['session_id' => $id]);
            }
            $ctx->audit('activate', 'sessions', $id);
        });
        request()->session()->forget('academic_session');

        return $ctx->summary();
    }
}
