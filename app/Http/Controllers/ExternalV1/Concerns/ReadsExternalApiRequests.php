<?php

namespace App\Http\Controllers\ExternalV1\Concerns;

use App\Models\ApiKey;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Helper bersama controller API eksternal v1 (T4E-PR1/PR3, #1088/#1122): API key dari middleware,
 * paginasi terbatas, dan format respons seragam.
 */
trait ReadsExternalApiRequests
{
    private const MAX_PER_PAGE = 100;

    /**
     * @template TModel
     *
     * @param  LengthAwarePaginator<int, TModel>  $paginator
     * @param  callable(TModel): array<string, mixed>  $mapper
     */
    private function respond(LengthAwarePaginator $paginator, callable $mapper): JsonResponse
    {
        return response()->json([
            'data' => $paginator->getCollection()->map($mapper)->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function apiKey(Request $request): ApiKey
    {
        $apiKey = $request->attributes->get('api_key');

        return $apiKey instanceof ApiKey ? $apiKey : throw new NotFoundHttpException;
    }

    private function perPage(Request $request): int
    {
        $raw = $request->query('per_page');
        $value = is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 15;

        return max(1, min(self::MAX_PER_PAGE, $value));
    }

    private function search(Request $request): ?string
    {
        $term = $request->query('search');

        return is_string($term) && trim($term) !== '' ? trim($term) : null;
    }

    private function statusFilter(Request $request): ?string
    {
        $status = $request->query('status');

        return is_string($status) && $status !== '' ? $status : null;
    }

    private function iso(?CarbonInterface $value): ?string
    {
        return $value?->toIso8601String();
    }
}
