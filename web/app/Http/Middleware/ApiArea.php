<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Extra check for API routes that reach into a second admin area (api.area:billing,write):
 * the user who made the token must still hold that access. Runs after ApiAuth.
 */
class ApiArea
{
    public function handle(Request $request, Closure $next, string $area, string $level = 'write'): Response
    {
        if (! ApiAuth::token($request)->creatorHolds($area, $level)) {
            return response()->json(['message' => 'The user who made this token no longer has this access.'], 403);
        }

        return $next($request);
    }
}
