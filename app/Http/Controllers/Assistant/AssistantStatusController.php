<?php

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssistantStatusController extends Controller
{
    public function __invoke(Request $request, AssistantStatusService $status): JsonResponse
    {
        return response()->json([
            ...$status->forUser($request->user(), app()->getLocale()),
            'sse_enabled' => (bool) config('assistant.sse_enabled', false),
        ]);
    }
}
