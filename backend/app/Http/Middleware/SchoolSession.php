<?php

namespace App\Http\Middleware;

use App\Services\SchoolAccess;
use Illuminate\Support\Facades\Auth;

class SchoolSession
{
    public function handle($request, \Closure $next)
    {
        $service = app(SchoolAccess::class);
        $session = $request->session();
        $context = $service->context($request->user());
        if (! $context || ! hash_equals($service->stamp($request->user()), (string) $session->get('school_stamp')) || $context['portal'] !== $session->get('school_portal')) {
            Auth::guard('web')->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Session expired.'], 401);
        }
        $ids = array_column($context['children'], 'id');
        $context['selected_student_id'] = in_array($session->get('child'), $ids, true) ? $session->get('child') : ($ids[0] ?? null);
        $request->attributes->set('school', $context);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
