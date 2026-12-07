<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\Pph21TerBracketRequest;
use App\Http\Resources\Hr\Pph21TerBracketResource;
use App\Models\Pph21TerBracket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD lapisan TER PPh 21 (T3A-PR4, #1037). Route key `ulid`.
 */
class Pph21TerBracketController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $query = Pph21TerBracket::query()->orderBy('category')->orderByDesc('effective_from')->orderBy('gross_from');

        $category = $request->input('category');

        if (is_string($category) && in_array($category, ['A', 'B', 'C'], true)) {
            $query->where('category', $category);
        }

        return Pph21TerBracketResource::collection($query->paginate($this->listPerPage($request, 100)))->response();
    }

    public function store(Pph21TerBracketRequest $request): JsonResponse
    {
        $row = Pph21TerBracket::query()->create($request->validated());

        return (new Pph21TerBracketResource($row))->response()->setStatusCode(201);
    }

    public function show(Pph21TerBracket $pph21TerBracket): JsonResponse
    {
        return (new Pph21TerBracketResource($pph21TerBracket))->response();
    }

    public function update(Pph21TerBracketRequest $request, Pph21TerBracket $pph21TerBracket): JsonResponse
    {
        $pph21TerBracket->update($request->validated());

        return (new Pph21TerBracketResource($pph21TerBracket))->response();
    }

    public function destroy(Pph21TerBracket $pph21TerBracket): JsonResponse
    {
        return $this->destroyModel($pph21TerBracket);
    }
}
