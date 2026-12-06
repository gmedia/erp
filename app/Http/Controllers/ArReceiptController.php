<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\ArReceipts\ExportArReceiptsAction;
use App\Actions\ArReceipts\IndexArReceiptsAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\DTOs\ArReceipts\UpdateArReceiptData;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\ArReceipts\ExportArReceiptRequest;
use App\Http\Requests\ArReceipts\IndexArReceiptRequest;
use App\Http\Requests\ArReceipts\StoreArReceiptRequest;
use App\Http\Requests\ArReceipts\UpdateArReceiptRequest;
use App\Http\Resources\ArReceipts\ArReceiptCollection;
use App\Http\Resources\ArReceipts\ArReceiptResource;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ArReceiptController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use StoresItemsInTransaction;

    public function index(IndexArReceiptRequest $request, IndexArReceiptsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $arReceipts = $action->execute($request);

        return (new ArReceiptCollection($arReceipts))->response();
    }

    public function store(
        StoreArReceiptRequest $request,
        SyncArReceiptAllocationsAction $syncAllocations,
        PostArReceiptJournalAction $postJournal
    ): JsonResponse {
        $validated = $request->validated();
        $allocations = $validated['allocations'];
        unset($validated['allocations']);

        // Branch-scoped operators may only create receipts in their own branch.
        $this->enforceBranchOnStore($validated);
        $validated['created_by'] = Auth::id();

        $isConfirmedOnCreate = ($validated['status'] ?? null) === 'confirmed';

        if ($isConfirmedOnCreate) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        $arReceipt = $this->storeWithSyncedItems(
            attributes: $validated,
            items: $allocations,
            creator: static fn (array $attributes): ArReceipt => ArReceipt::create($attributes),
            assignDocumentNumber: function (ArReceipt $arReceipt): void {
                $this->assignSequentialDocumentNumber($arReceipt, 'receipt_number', 'RCV');
            },
            syncItems: function (ArReceipt $arReceipt, array $allocations) use ($syncAllocations): void {
                $syncAllocations->execute($arReceipt, $allocations);
            },
            afterCommit: $isConfirmedOnCreate
                ? function (ArReceipt $arReceipt) use ($postJournal): void {
                    $postJournal->execute($arReceipt->refresh());
                }
            : null,
        );

        return (new ArReceiptResource($this->loadResourceRelations($arReceipt)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ArReceipt $arReceipt): JsonResponse
    {
        $this->abortUnlessBranchInScope($arReceipt->branch_id);

        return (new ArReceiptResource($this->loadResourceRelations($arReceipt)))->response();
    }

    public function update(
        UpdateArReceiptRequest $request,
        ArReceipt $arReceipt,
        SyncArReceiptAllocationsAction $syncAllocations,
        PostArReceiptJournalAction $postJournal,
        ReverseDocumentJournalAction $reverseJournal,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($arReceipt->branch_id);

        $validated = $request->validated();
        $allocations = $validated['allocations'] ?? null;
        unset($validated['allocations']);

        // Branch-scoped operators cannot move a receipt to another branch.
        $this->stripBranchIfScoped($validated);

        // Issue #375 (review #426 butir 5): receipt terposting menurut status dibatalkan lewat jalur
        // ini walau jurnalnya kosong (data lama), supaya alokasi dilepas dan sisa invoice dihitung ulang.
        $targetStatus = $validated['status'] ?? null;
        $isPostedCancel = in_array($targetStatus, ['cancelled', 'void'], true)
            && $arReceipt->status !== 'draft'
            && $arReceipt->status !== $targetStatus;

        if ($isPostedCancel) {
            $this->cancelPostedDocument(
                document: $arReceipt,
                attributes: $validated,
                blockers: [],
                reference: $arReceipt->receipt_number,
                label: 'Receipt',
                reverseJournal: $reverseJournal,
                release: static function (Model $document) use ($syncAllocations): void {
                    /** @var ArReceipt $receipt */
                    $receipt = $document;
                    $syncAllocations->releaseAllocations($receipt);
                },
            );

            return (new ArReceiptResource($this->loadResourceRelations($arReceipt)))->response();
        }

        $isNewlyConfirmed = ($validated['status'] ?? null) === 'confirmed' && $arReceipt->confirmed_at === null;

        if ($isNewlyConfirmed) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        // B4: dihitung sebelum update() karena setelahnya mata uang tersimpan sudah berubah.
        $currencyChanged = $syncAllocations->currencyChangesWithoutRate($arReceipt, $validated);

        DB::transaction(function () use (
            $arReceipt,
            $validated,
            $allocations,
            $syncAllocations,
            $postJournal,
            $isNewlyConfirmed,
            $currencyChanged
        ): void {
            $this->updateWithSyncedItems(
                model: $arReceipt,
                attributes: $validated,
                items: $allocations,
                payloadResolver: static fn (array $attributes): array => UpdateArReceiptData::fromArray(
                    $attributes
                )->toArray(),
                syncItems: function (ArReceipt $arReceipt, array $allocations) use ($syncAllocations): void {
                    $syncAllocations->execute($arReceipt, $allocations);
                },
                afterCommit: $isNewlyConfirmed
                    ? function (ArReceipt $arReceipt) use ($postJournal): void {
                        $postJournal->execute($arReceipt->refresh());
                    }
                : null,
            );

            // B4: draft PUT tanpa allocations (mata uang/kurs/tanggal/total berubah) -> ulang kurs & base.
            if ($allocations === null && ! $isNewlyConfirmed) {
                $syncAllocations->refreshDocumentFx($arReceipt->refresh(), $validated, $currencyChanged);
            }

            // Confirm status-only (tanpa payload allocations): validasi ulang alokasi tersimpan,
            // kunci slip, dan tandai slip allocated dengan ar_receipt_id terisi.
            if ($allocations === null && $isNewlyConfirmed) {
                $syncAllocations->confirmStoredAllocations($arReceipt->refresh());
            }

            // Status-only change (no allocations payload, e.g. cancel/void) must still
            // release invoice balances that were counted from this receipt.
            if ($allocations === null && ! $isNewlyConfirmed) {
                $syncAllocations->refreshInvoices(
                    $arReceipt->allocations()->pluck('customer_invoice_id')
                );
            }
        });

        return (new ArReceiptResource($this->loadResourceRelations($arReceipt)))->response();
    }

    public function destroy(ArReceipt $arReceipt): JsonResponse
    {
        $this->abortUnlessBranchInScope($arReceipt->branch_id);

        return $this->destroyDraftDocument($arReceipt, function () use ($arReceipt): void {
            DB::transaction(function () use ($arReceipt): void {
                /** @var ArReceiptAllocation $allocation */
                foreach ($arReceipt->allocations()->with('customerInvoice')->get() as $allocation) {
                    $invoice = $allocation->customerInvoice;

                    $newAmountReceived = (float) $invoice->amount_received - (float) $allocation->allocated_amount;
                    $clampedAmount = max(0, $newAmountReceived);
                    $withholdingTotal = (float) $invoice->withholding_tax_amount;
                    $invoice->update([
                        'amount_received' => (string) $clampedAmount,
                        'amount_due' => (string) (
                            (float) $invoice->grand_total
                            - $clampedAmount
                            - (float) $invoice->credit_note_amount
                            - $withholdingTotal
                        ),
                    ]);
                    $invoice->updatePaymentStatus();
                }
                $arReceipt->delete();
            });
        });
    }

    public function export(ExportArReceiptRequest $request, ExportArReceiptsAction $action): JsonResponse
    {
        return $action->execute($request);
    }

    protected function resourceRelations(): array
    {
        return [
            'customer', 'branch', 'fiscalYear', 'bankAccount',
            'creator', 'confirmer', 'allocations.customerInvoice',
        ];
    }
}
