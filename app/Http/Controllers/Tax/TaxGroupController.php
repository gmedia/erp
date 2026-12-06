<?php

namespace App\Http\Controllers\Tax;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tax\Concerns\AppliesTaxMasterIndexFilters;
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
    use AppliesTaxMasterIndexFilters;

    public function __construct(private readonly TaxRuleLookupService $lookup) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->applyTaxMasterActiveFilter(
            $this->applyTaxMasterSearchFilter(TaxGroup::query()->orderBy('code'), $request),
            $request,
        );

        return TaxGroupResource::collection($query->paginate($this->taxMasterPerPage($request)))->response();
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
