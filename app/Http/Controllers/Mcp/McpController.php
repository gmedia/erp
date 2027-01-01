<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateScopedApiKey;
use App\Models\ApiKey;
use App\Services\Assistant\Mcp\McpServer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoint HTTP JSON-RPC 2.0 MCP read-only (opt-in, #2295).
 *
 * Diautentikasi lewat middleware `api.key:mcp:read`; perusahaan aktif dan cabang
 * selalu diturunkan dari ApiKey terautentikasi, bukan dari argumen pemanggil.
 */
final class McpController extends Controller
{
    public function __invoke(Request $request, McpServer $server): Response
    {
        /** @var ApiKey $apiKey */
        $apiKey = $request->attributes->get(AuthenticateScopedApiKey::ATTRIBUTE);

        return $server->handleHttpRequest($request, $apiKey);
    }
}
