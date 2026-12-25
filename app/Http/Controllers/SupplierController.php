<?php

namespace App\Http\Controllers;

use App\Actions\Suppliers\ExportSuppliersAction;
use App\Actions\Suppliers\ImportSuppliersAction;
use App\Actions\Suppliers\IndexSuppliersAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Domain\Suppliers\SupplierFilterService;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\PersistsCustomFieldValues;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Suppliers\ExportSupplierRequest;
use App\Http\Requests\Suppliers\ImportSupplierRequest;
use App\Http\Requests\Suppliers\IndexSupplierRequest;
use App\Http\Requests\Suppliers\StoreSupplierRequest;
use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use App\Http\Resources\Suppliers\SupplierCollection;
use App\Http\Resources\Suppliers\SupplierResource;
use App\Models\PortalAccount;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    use PersistsCustomFieldValues;
    use ResolvesCompanyScope;

    /**
     * Display a listing of the resource.
     */
    public function index(IndexSupplierRequest $request): JsonResponse
    {
        $suppliers = (new IndexSuppliersAction(app(SupplierFilterService::class)))->execute($request, $this->activeCompanyId($request));

        return (new SupplierCollection($suppliers))->response();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreSupplierRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $companyId = $this->stampActiveCompany($request, $validated);

        $supplier = DB::transaction(function () use ($request, $validated, $customFields, $companyId): Supplier {
            $supplier = Supplier::create($validated);
            $this->persistCustomFields($request, $customFields, 'suppliers', $supplier->id, $companyId);

            return $supplier;
        });

        return (new SupplierResource($supplier))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Supplier $supplier): JsonResponse
    {
        $supplier->load(['branch', 'category']);

        return (new SupplierResource($supplier))->response();
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateSupplierRequest $request, Supplier $supplier): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $companyId = $this->activeCompanyId($request);

        DB::transaction(function () use ($request, $supplier, $validated, $customFields, $companyId): void {
            $supplier->update($validated);
            $this->persistCustomFields($request, $customFields, 'suppliers', $supplier->id, $companyId);
        });

        return (new SupplierResource($supplier))->response();
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Supplier $supplier): JsonResponse
    {
        // FK portal_accounts.supplier_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (PortalAccount::query()->where('supplier_id', $supplier->id)->exists()) {
            throw ApiErrorException::translated(422, 'supplier.has_portal_accounts', 'supplier.cannot_delete_has_portal_accounts');
        }

        // FK subcontract_orders.supplier_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (SubcontractOrder::query()->where('supplier_id', $supplier->id)->exists()) {
            throw ApiErrorException::translated(422, 'supplier.has_subcontract_orders', 'supplier.cannot_delete_has_subcontract_orders');
        }

        // FK RESTRICT lain (supplier_bills, purchase_orders, dll.) dijawab 422 via fallback destroyModel.
        return $this->destroyModel($supplier, 'supplier.in_use', 'supplier.cannot_delete_in_use');
    }

    /**
     * Export suppliers to Excel.
     */
    public function export(ExportSupplierRequest $request, ExportSuppliersAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    /**
     * Import suppliers from an Excel file.
     */
    public function import(ImportSupplierRequest $request, ConsumeImportSpreadsheetAction $consume): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $summary = $consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => (new ImportSuppliersAction)->execute($file, $companyId),
        );

        return response()->json($summary);
    }
}
