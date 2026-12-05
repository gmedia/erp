<?php

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\AssistantGuideSearchRequest;
use App\Http\Resources\Assistant\AssistantGuideHitResource;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use Illuminate\Http\JsonResponse;

class AssistantGuideController extends Controller
{
    public function __invoke(AssistantGuideSearchRequest $request, KnowledgeSearch $search): JsonResponse
    {
        $query = (string) $request->validated('q');
        $hits = $search->search($query, $request->limit());

        return response()->json([
            'query' => $query,
            'results' => AssistantGuideHitResource::collection($hits)->resolve(),
        ]);
    }
}
