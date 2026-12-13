<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->status !== 'active' || $user->trashed()) {
            return response()->json([
                'message' => 'This account is disabled.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
