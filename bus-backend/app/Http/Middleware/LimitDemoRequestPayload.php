<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LimitDemoRequestPayload
{
    private const MAX_BYTES = 4096;

    public function handle(Request $request, Closure $next): Response
    {
        $contentLength = $request->server('CONTENT_LENGTH');

        if (($contentLength !== null && (int) $contentLength > self::MAX_BYTES)
            || strlen($request->getContent()) > self::MAX_BYTES) {
            return response()->json(['message' => 'The request is too large.'], 413);
        }

        if (!$request->isJson()) {
            return response()->json(['message' => 'A JSON request body is required.'], 415);
        }

        return $next($request);
    }
}
