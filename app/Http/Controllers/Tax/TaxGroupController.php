<?php

namespace App\Http\Controllers\Tax;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\StoreTaxGroupRequest;
use App\Http\Resources\Tax\TaxGroupResource;
use App\Models\TaxGroup;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Master grup pajak (blueprint T1A §3.2 A). Setiap mutasi menginvalidasi cache aturan pajak.
 */
class TaxGroupController extends Controller
{
    public function __construct(private readonly TaxRuleLookupService $lookup) {}

    public function index(Request $request): JsonResponse
    {
        $query = TaxGroup::query()->orderBy('code');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($inner) use ($escaped): void {
                $inner->where('code', 'like', "%{$escaped}%")
                    ->orWhere('name', 'like', "%{$escaped}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        return TaxGroupResource::collection($query->paginate($perPage))->response();
    }

    public function store(StoreTaxGroupRequest $request): JsonResponse
    {
        $group = TaxGroup::query()->create($request->validated());
        $group->refresh();
        $this->lookup->invalidateCache();

        return (new TaxGroupResource($group))
            ->response()
            ->setStatusCode(201);
    }

    public function show(TaxGroup $taxGroup): JsonResponse
    {
        return (new TaxGroupResource($taxGroup))->response();
    }

    public function update(StoreTaxGroupRequest $request, TaxGroup $taxGroup): JsonResponse
    {
        $taxGroup->update($request->validated());
        $this->lookup->invalidateCache();

        return (new TaxGroupResource($taxGroup->refresh()))->response();
    }

    public function destroy(TaxGroup $taxGroup): JsonResponse
    {
        $response = $this->destroyModel($taxGroup);
        $this->lookup->invalidateCache();

        return $response;
    }
}
