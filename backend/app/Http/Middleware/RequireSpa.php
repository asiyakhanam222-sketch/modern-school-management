<?php

namespace App\Http\Middleware;

class RequireSpa
{
    public function handle($request, \Closure $next)
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'Stateful SPA session required.'], 401);
        }

        return $next($request);
    }
}
