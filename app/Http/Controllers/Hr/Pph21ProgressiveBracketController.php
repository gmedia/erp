<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\Pph21ProgressiveBracketRequest;
use App\Http\Resources\Hr\Pph21ProgressiveBracketResource;
use App\Models\Pph21ProgressiveBracket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD lapisan progresif Pasal 17 (T3A-PR4, #1037). Route key `ulid`.
 */
class Pph21ProgressiveBracketController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $rows = Pph21ProgressiveBracket::query()
            ->orderByDesc('effective_from')
            ->orderBy('taxable_from')
            ->paginate($this->listPerPage($request, 100));

        return Pph21ProgressiveBracketResource::collection($rows)->response();
    }

    public function store(Pph21ProgressiveBracketRequest $request): JsonResponse
    {
        $row = Pph21ProgressiveBracket::query()->create($request->validated());

        return (new Pph21ProgressiveBracketResource($row))->response()->setStatusCode(201);
    }

    public function show(Pph21ProgressiveBracket $pph21ProgressiveBracket): JsonResponse
    {
        return (new Pph21ProgressiveBracketResource($pph21ProgressiveBracket))->response();
    }

    public function update(Pph21ProgressiveBracketRequest $request, Pph21ProgressiveBracket $pph21ProgressiveBracket): JsonResponse
    {
        $pph21ProgressiveBracket->update($request->validated());

        return (new Pph21ProgressiveBracketResource($pph21ProgressiveBracket))->response();
    }

    public function destroy(Pph21ProgressiveBracket $pph21ProgressiveBracket): JsonResponse
    {
        return $this->destroyModel($pph21ProgressiveBracket);
    }
}
