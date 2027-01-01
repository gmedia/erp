<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengembalikan HTTP 404 saat server MCP tidak diaktifkan (MCP_ENABLED=false),
 * sehingga instalasi non-opt-in tidak mengekspos keberadaan endpoint maupun auth.
 */
final class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('mcp.enabled', false)) {
            return response()->json(['message' => 'Not Found.'], 404);
        }

        return $next($request);
    }
}
