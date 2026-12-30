<?php

namespace App\Http\Middleware;

class RequirePermission
{
    public function handle($request, \Closure $next, string $ability)
    {
        $grants = $request->attributes->get('school')['permissions'];
        abort_unless(in_array('*', $grants, true) || in_array($ability, $grants, true), 403);

        return $next($request);
    }
}
