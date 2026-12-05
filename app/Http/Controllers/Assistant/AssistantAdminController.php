<?php

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\AssistantAdminUsageRequest;
use App\Services\Assistant\AssistantAdminUsageService;
use Illuminate\Http\JsonResponse;

class AssistantAdminController extends Controller
{
    public function __invoke(AssistantAdminUsageRequest $request, AssistantAdminUsageService $usage): JsonResponse
    {
        return response()->json($usage->summary($request->days()));
    }
}
