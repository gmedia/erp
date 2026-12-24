<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\CreditNotes\ApplyCreditNoteAction;
use App\Actions\CreditNotes\ExportCreditNotesAction;
use App\Actions\CreditNotes\IndexCreditNotesAction;
use App\Actions\CreditNotes\SyncCreditNoteItemsAction;
use App\Actions\SalesOrders\RefreshSalesOrderBilledStatusAction;
use App\DTOs\CreditNotes\UpdateCreditNoteData;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\GuardsBranchReferences;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\CreditNotes\ExportCreditNoteRequest;
use App\Http\Requests\CreditNotes\IndexCreditNoteRequest;
use App\Http\Requests\CreditNotes\StoreCreditNoteRequest;
use App\Http\Requests\CreditNotes\UpdateCreditNoteRequest;
use App\Http\Resources\CreditNotes\CreditNoteCollection;
use App\Http\Resources\CreditNotes\CreditNoteResource;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreditNoteController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use GuardsBranchReferences;
    use LoadsResourceRelations;
    use StoresItemsInTransaction;

    public function index(IndexCreditNoteRequest $request, IndexCreditNotesAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $creditNotes = $action->execute($request, $this->activeCompanyId($request));

        return (new CreditNoteCollection($creditNotes))->response();
    }

    public function store(
        StoreCreditNoteRequest $request,
        SyncCreditNoteItemsAction $syncItems,
        ApplyCreditNoteAction $applyAction
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);
        $items = $validated['items'];
        unset($validated['items']);

        $validated['created_by'] = Auth::id();

        $shouldApply = ($validated['status'] ?? null) === 'applied';
        if ($shouldApply) {
            $validated['status'] = 'confirmed';
        }

        try {
            $creditNote = $this->storeWithSyncedItems(
                attributes: $validated,
                items: $items,
                creator: static fn (array $attributes): CreditNote => CreditNote::create($attributes),
                assignDocumentNumber: function (CreditNote $creditNote): void {
                    $this->assignSequentialDocumentNumber($creditNote, 'credit_note_number', 'CN');
                },
                syncItems: function (CreditNote $creditNote, array $items) use ($syncItems): void {
                    $syncItems->execute($creditNote, $items);
                },
                afterCommit: $shouldApply
                    ? static function (CreditNote $creditNote) use ($applyAction): void {
                        $applyAction->execute($creditNote);
                    }
                : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new CreditNoteResource($this->loadResourceRelations($creditNote)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(CreditNote $creditNote): JsonResponse
    {
        $this->abortUnlessBranchInScope($creditNote->branch_id);

        return (new CreditNoteResource($this->loadResourceRelations($creditNote)))->response();
    }

    public function update(
        UpdateCreditNoteRequest $request,
        CreditNote $creditNote,
        SyncCreditNoteItemsAction $syncItems,
        ApplyCreditNoteAction $applyAction,
        ReverseDocumentJournalAction $reverseJournal,
        RefreshSalesOrderBilledStatusAction $refreshBilledStatus,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($creditNote->branch_id);

        if ($request->changesSalesReturnValues($creditNote)) {
            throw ApiErrorException::translated(422, 'credit_note.return_values_locked', 'credit_notes.return_values_locked');
        }

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        // Issue #375 (review #426 butir 5): credit note terposting menurut status dibatalkan lewat jalur
        // ini walau jurnalnya kosong (data lama), supaya credit_note_amount invoice dihitung ulang.
        $targetStatus = $validated['status'] ?? null;
        $isPostedCancel = in_array($targetStatus, ['cancelled', 'void'], true)
            && $creditNote->status !== 'draft'
            && $creditNote->status !== $targetStatus;

        if ($isPostedCancel) {
            // #2058: nota kredit retur yang batal mengubah batas tagih pesanan asalnya.
            $refreshBilledStatus->execute($creditNote->salesReturn?->sales_order_id, fn () => $this->cancelPostedDocument(
                document: $creditNote,
                attributes: $validated,
                blockers: [],
                reference: $creditNote->credit_note_number,
                label: 'Credit Note',
                reverseJournal: $reverseJournal,
                release: static function (Model $document): void {
                    /** @var CreditNote $document */
                    /** @var CustomerInvoice|null $invoice */
                    $invoice = $document->customerInvoice()->lockForUpdate()->first();
                    if ($invoice === null) {
                        return;
                    }

                    // Hanya credit note applied yang mengurangi invoice; yang baru confirmed tidak.
                    $creditNoteAmount = (float) $invoice->creditNotes()
                        ->where('status', 'applied')
                        ->sum('grand_total');
                    $invoice->update([
                        'credit_note_amount' => (string) $creditNoteAmount,
                        'amount_due' => (string) (
                            (float) $invoice->grand_total
                            - (float) $invoice->amount_received
                            - $creditNoteAmount
                            - (float) $invoice->withholding_tax_amount
                        ),
                    ]);
                    $invoice->updatePaymentStatus();
                },
            ));

            return (new CreditNoteResource($this->loadResourceRelations($creditNote)))->response();
        }

        $shouldApply = ($validated['status'] ?? null) === 'applied'
            && $creditNote->status !== 'applied';
        if ($shouldApply) {
            $validated['status'] = 'confirmed';
        }

        if (($validated['status'] ?? null) === 'confirmed' && $creditNote->confirmed_at === null) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        // B4: credit note mewarisi mata uang invoice; invoice yang berganti dihitung sebelum update().
        $invoiceChanged = array_key_exists('customer_invoice_id', $validated)
            && (int) $validated['customer_invoice_id'] !== (int) $creditNote->customer_invoice_id;

        try {
            // Blocker #2b: header, FX, dan apply dalam SATU transaksi; exception apply men-rollback semuanya.
            DB::transaction(function () use ($creditNote, $validated, $items, $syncItems, $applyAction, $shouldApply, $invoiceChanged): void {
                $this->updateWithSyncedItems(
                    model: $creditNote,
                    attributes: $validated,
                    items: $items,
                    payloadResolver: static fn (array $attributes): array => UpdateCreditNoteData::fromArray(
                        $attributes
                    )->toArray(),
                    syncItems: function (CreditNote $creditNote, array $items) use ($syncItems, $validated, $invoiceChanged): void {
                        $syncItems->resetRateBeforeSync($creditNote, $validated, $invoiceChanged);
                        $syncItems->execute($creditNote, $items);
                    },
                    afterCommit: null,
                );

                // B4 + Blocker #2a: PUT tanpa items (termasuk saat status ikut applied) -> ulang kurs & base_*.
                if ($items === null) {
                    $syncItems->refreshHeaderFx($creditNote->refresh(), $validated, $invoiceChanged);
                }

                if ($shouldApply) {
                    $applyAction->execute($creditNote->refresh());
                }
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return (new CreditNoteResource($this->loadResourceRelations($creditNote)))->response();
    }

    public function destroy(CreditNote $creditNote): JsonResponse
    {
        $this->abortUnlessBranchInScope($creditNote->branch_id);

        return $this->destroyDraftDocument($creditNote);
    }

    public function apply(CreditNote $creditNote, ApplyCreditNoteAction $action): JsonResponse
    {
        $this->abortUnlessBranchInScope($creditNote->branch_id);

        try {
            $creditNote = $action->execute($creditNote);

            return (new CreditNoteResource($this->loadResourceRelations($creditNote)))->response();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function export(ExportCreditNoteRequest $request, ExportCreditNotesAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function resourceRelations(): array
    {
        return [
            'customer', 'customerInvoice', 'branch', 'department', 'fiscalYear',
            'creator', 'confirmer', 'items.product', 'items.account',
        ];
    }

    protected function branchReferences(): array
    {
        return ['customer_invoice_id' => CustomerInvoice::class];
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'customer_invoice_id' => CustomerInvoice::class,
            'items.*.product_id' => Product::class,
        ];
    }
}
