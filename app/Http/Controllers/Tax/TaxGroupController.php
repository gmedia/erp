<?php

namespace App\Http\Controllers\Tax;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tax\Concerns\AppliesTaxMasterIndexFilters;
use App\Http\Requests\Tax\StoreTaxGroupRequest;
use App\Http\Resources\Tax\TaxGroupResource;
use App\Models\TaxGroup;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Master grup pajak (blueprint T1A §3.2 A). Setiap mutasi menginvalidasi cache aturan pajak.
 *
 * Semua perusahaan boleh membaca karena perusahaan baru memakai grup yang sudah ada; hanya perusahaan pemilik yang boleh
 * mengubah atau menghapus.
 */
class TaxGroupController extends Controller
{
    use AppliesTaxMasterIndexFilters;
    use ResolvesCompanyScope;

    public function __construct(private readonly TaxRuleLookupService $lookup) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->applyTaxMasterActiveFilter(
            $this->applyTaxMasterSearchFilter(TaxGroup::query()->orderBy('code'), $request),
            $request,
        );

        // Formulir aturan pajak: aturan hanya boleh masuk ke grup milik perusahaan aktif.
        if ($request->boolean('owned')) {
            CompanyQueryScope::apply($query, $this->activeCompanyId($request));
        }

        return TaxGroupResource::collection($query->paginate($this->taxMasterPerPage($request)))->response();
    }

    public function store(StoreTaxGroupRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);

        $group = TaxGroup::query()->create($validated);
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

    protected function foreignRecordsAreReadable(): bool
    {
        return true;
    }
}
