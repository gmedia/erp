<?php

use App\Http\Controllers\Mcp\McpController;
use App\Http\Middleware\EnsureMcpEnabled;
use Illuminate\Support\Facades\Route;

// Server MCP HTTP JSON-RPC 2.0 read-only (opt-in via MCP_ENABLED=true, #2295).
// Dimuat di routes/api.php tanpa `throttle:api` (limiter per-key ada di `api.key:mcp:read`).
Route::post('mcp', McpController::class)
    ->middleware([EnsureMcpEnabled::class, 'api.key:mcp:read']);
