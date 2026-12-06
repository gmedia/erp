<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Tax\CreateNotaReturAction;
use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Actions\Tax\DeleteTaxInvoiceAction;
use App\Actions\Tax\ReplaceTaxInvoiceAction;
use App\Actions\Tax\TransitionTaxInvoiceAction;
use App\Actions\Tax\UpdateTaxInvoiceAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\CreateNotaReturRequest;
use App\Http\Requests\Tax\ReplaceTaxInvoiceRequest;
use App\Http\Requests\Tax\StoreTaxInvoiceRequest;
use App\Http\Requests\Tax\UpdateTaxInvoiceRequest;
use App\Http\Resources\Tax\TaxInvoiceResource;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Faktur Pajak, Faktur Pengganti, dan Nota Retur (blueprint T1A §3.2-D).
 *
 * Keamanan cabang: setiap record `{tax_invoice}` diperiksa scope cabangnya sebelum dipakai.
 * Penolakan selalu 404 agar keberadaan record cabang lain tidak bocor.
 */
class TaxInvoiceController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchFromRequest($request);

        $query = TaxInvoice::query()->orderByDesc('tax_date')->orderByDesc('id');
        $query = $this->scoped($query, $allowedBranchId, TaxInvoice::class);

        $query
            ->when(is_string($request->query('direction')) && $request->query('direction') !== '', fn ($q) => $q->where('direction', $request->query('direction')))
            ->when(is_string($request->query('document_kind')) && $request->query('document_kind') !== '', fn ($q) => $q->where('document_kind', $request->query('document_kind')))
            ->when(is_string($request->query('status')) && $request->query('status') !== '', fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->query('tax_period_year'), fn ($q, $v) => $q->where('tax_period_year', (int) $v))
            ->when($request->query('tax_period_month'), fn ($q, $v) => $q->where('tax_period_month', (int) $v))
            ->when(is_string($request->query('search')) && $request->query('search') !== '', function ($q) use ($request): void {
                $term = '%' . addcslashes((string) $request->query('search'), '%_\\') . '%';
                $q->where(fn ($inner) => $inner
                    ->where('tax_invoice_number', 'like', $term)
                    ->orWhere('counterparty_name', 'like', $term));
            });

        return TaxInvoiceResource::collection($query->paginate(15))->response();
    }

    public function show(TaxInvoice $taxInvoice): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        return (new TaxInvoiceResource($taxInvoice))->response();
    }

    public function store(StoreTaxInvoiceRequest $request, CreateTaxInvoiceAction $action): JsonResponse
    {
        $validated = $request->validated();
        $allowedBranchId = $this->resolveBranchScope(null);

        $sourceBranchId = $this->sourceBranchId($validated['source_type'], (int) $validated['source_id']);
        $this->ensureRecordInAllowedBranch($sourceBranchId, $allowedBranchId);

        $taxInvoice = $action->execute([...$validated, 'created_by' => $request->user()?->id]);

        return (new TaxInvoiceResource($taxInvoice))->response()->setStatusCode(201);
    }

    public function update(UpdateTaxInvoiceRequest $request, TaxInvoice $taxInvoice, UpdateTaxInvoiceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        return (new TaxInvoiceResource($action->execute($taxInvoice, $request->validated())))->response();
    }

    public function ready(TaxInvoice $taxInvoice, TransitionTaxInvoiceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        return (new TaxInvoiceResource($action->markReady($taxInvoice)))->response();
    }

    public function replace(ReplaceTaxInvoiceRequest $request, TaxInvoice $taxInvoice, ReplaceTaxInvoiceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        $replacement = $action->execute($taxInvoice, [...$request->validated(), 'created_by' => $request->user()?->id]);

        return (new TaxInvoiceResource($replacement))->response()->setStatusCode(201);
    }

    public function notaRetur(CreateNotaReturRequest $request, TaxInvoice $taxInvoice, CreateNotaReturAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validated();
        $allowedBranchId = $this->resolveBranchScope(null);

        // ID tak ada dan ID cabang lain sama-sama 404 (tanpa oracle keberadaan lintas cabang).
        $creditNote = CreditNote::query()->find((int) $validated['credit_note_id']);

        if ($creditNote === null) {
            throw new NotFoundHttpException;
        }

        $this->ensureRecordInAllowedBranch((int) $creditNote->branch_id, $allowedBranchId);

        $nota = $action->execute($taxInvoice, $creditNote, [...$validated, 'created_by' => $request->user()?->id]);

        return (new TaxInvoiceResource($nota))->response()->setStatusCode(201);
    }

    public function cancel(Request $request, TaxInvoice $taxInvoice, TransitionTaxInvoiceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        return (new TaxInvoiceResource($action->cancel($taxInvoice)))->response();
    }

    public function destroy(TaxInvoice $taxInvoice, DeleteTaxInvoiceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($taxInvoice->branch_id, $this->resolveBranchScope(null));

        $action->execute($taxInvoice);

        return response()->json(null, 204);
    }

    /**
     * Cabang dokumen sumber (CustomerInvoice/SupplierBill) untuk guard create.
     */
    private function sourceBranchId(string $sourceType, int $sourceId): ?int
    {
        $branchId = match ($sourceType) {
            CustomerInvoice::class => CustomerInvoice::query()->whereKey($sourceId)->value('branch_id'),
            SupplierBill::class => SupplierBill::query()->whereKey($sourceId)->value('branch_id'),
            default => null,
        };

        return $branchId !== null ? (int) $branchId : null;
    }
}
