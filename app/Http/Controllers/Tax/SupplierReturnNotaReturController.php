<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Tax\CreatePurchaseNotaReturAction;
use App\Actions\Tax\ListPurchaseNotaReturOriginalsAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\CreatePurchaseNotaReturRequest;
use App\Http\Resources\Tax\TaxInvoiceResource;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Nota retur pembelian milik satu retur pemasok (#2252). Siklus berikutnya (siap ekspor, batal, hapus) memakai
 * {@see TaxInvoiceController}.
 */
class SupplierReturnNotaReturController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * Nota yang berlaku, atau faktur masukan yang bisa dipilih beserta DPP dan PPN hasil hitungan server.
     */
    public function show(Request $request, SupplierReturn $supplierReturn, ListPurchaseNotaReturOriginalsAction $originals): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureSupplierReturnInBranchScope($supplierReturn, $allowedBranchId);
        $note = $supplierReturn->activeNotaRetur;
        $isVisible = $note !== null && ($allowedBranchId === null || $note->branch_id === $allowedBranchId);
        $canCreate = $note === null && $supplierReturn->status === 'confirmed';

        return response()->json(['data' => [
            'note' => $isVisible ? new TaxInvoiceResource($note) : null,
            'can_create' => $canCreate,
            'originals' => $canCreate
                ? $originals->execute($supplierReturn, $this->activeCompanyId($request), $allowedBranchId)
                : [],
        ]]);
    }

    public function store(
        CreatePurchaseNotaReturRequest $request,
        SupplierReturn $supplierReturn,
        CreatePurchaseNotaReturAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureSupplierReturnInBranchScope($supplierReturn, $allowedBranchId);
        $original = TaxInvoice::query()->find((int) $validated['original_tax_invoice_id'])
            ?? throw new NotFoundHttpException;
        $this->ensureRecordInAllowedBranch($original->branch_id, $allowedBranchId);

        $note = $action->execute($supplierReturn, $original, [
            'tax_invoice_number' => (string) $validated['tax_invoice_number'],
            'tax_date' => (string) $validated['tax_date'],
            'created_by' => $request->user()?->id,
        ]);

        return (new TaxInvoiceResource($note))->response()->setStatusCode(201);
    }

    protected function payloadReferences(): array
    {
        return ['original_tax_invoice_id' => TaxInvoice::class];
    }

    private function ensureSupplierReturnInBranchScope(SupplierReturn $supplierReturn, ?int $allowedBranchId): void
    {
        if ($allowedBranchId === null) {
            return;
        }

        $branchId = $supplierReturn->warehouse()->value('branch_id');
        $this->ensureRecordInAllowedBranch($branchId !== null ? (int) $branchId : null, $allowedBranchId);
    }
}
