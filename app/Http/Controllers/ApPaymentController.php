<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\ApPayments\ExportApPaymentsAction;
use App\Actions\ApPayments\IndexApPaymentsAction;
use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\DTOs\ApPayments\UpdateApPaymentData;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\GuardsBranchReferences;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\ApPayments\ExportApPaymentRequest;
use App\Http\Requests\ApPayments\IndexApPaymentRequest;
use App\Http\Requests\ApPayments\StoreApPaymentRequest;
use App\Http\Requests\ApPayments\UpdateApPaymentRequest;
use App\Http\Resources\ApPayments\ApPaymentCollection;
use App\Http\Resources\ApPayments\ApPaymentResource;
use App\Models\ApDisbursementBatch;
use App\Models\ApDisbursementBatchItem;
use App\Models\ApPayment;
use App\Models\Supplier;
use App\Models\SupplierBill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ApPaymentController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use GuardsBranchReferences;
    use LoadsResourceRelations;
    use StoresItemsInTransaction;

    public function index(IndexApPaymentRequest $request, IndexApPaymentsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $apPayments = $action->execute($request, $this->activeCompanyId($request));

        return (new ApPaymentCollection($apPayments))->response();
    }

    public function store(
        StoreApPaymentRequest $request,
        SyncApPaymentAllocationsAction $syncAllocations,
        PostApPaymentJournalAction $postJournal
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $allocations = $validated['allocations'];
        unset($validated['allocations']);

        // Branch-scoped operators may only create payments in their own branch.
        $this->enforceBranchOnStore($validated);
        $validated['created_by'] = Auth::id();
        $validated['total_allocated'] = 0;
        $validated['total_unallocated'] = $validated['total_amount'];

        $isConfirmedOnCreate = ($validated['status'] ?? null) === 'confirmed';

        if ($isConfirmedOnCreate) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        $apPayment = $this->storeWithSyncedItems(
            attributes: $validated,
            items: $allocations,
            creator: static fn (array $attributes): ApPayment => ApPayment::create($attributes),
            assignDocumentNumber: function (ApPayment $apPayment): void {
                $this->assignSequentialDocumentNumber($apPayment, 'payment_number', 'PAY');
            },
            syncItems: function (ApPayment $apPayment, array $allocations) use ($syncAllocations): void {
                $syncAllocations->execute($apPayment, $allocations);
            },
            afterCommit: $isConfirmedOnCreate
                ? function (ApPayment $apPayment) use ($postJournal): void {
                    $postJournal->execute($apPayment->refresh());
                }
            : null,
        );

        return (new ApPaymentResource($this->loadResourceRelations($apPayment)))->response()->setStatusCode(201);
    }

    public function show(ApPayment $apPayment): JsonResponse
    {
        $this->abortUnlessBranchInScope($apPayment->branch_id);

        return (new ApPaymentResource($this->loadResourceRelations($apPayment)))->response();
    }

    public function update(
        UpdateApPaymentRequest $request,
        ApPayment $apPayment,
        SyncApPaymentAllocationsAction $syncAllocations,
        PostApPaymentJournalAction $postJournal,
        ReverseDocumentJournalAction $reverseJournal,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($apPayment->branch_id);

        $validated = $request->validated();
        $allocations = $validated['allocations'] ?? null;
        unset($validated['allocations']);

        // Branch-scoped operators cannot move a payment to another branch.
        $this->stripBranchIfScoped($validated);

        // Issue #375 (review #426 butir 5): payment terposting menurut status dibatalkan lewat jalur
        // ini walau jurnalnya kosong (data lama), supaya alokasi dilepas dan sisa bill dihitung ulang.
        $targetStatus = $validated['status'] ?? null;
        $isPostedCancel = in_array($targetStatus, ['cancelled', 'void'], true)
            && $apPayment->status !== 'draft'
            && $apPayment->status !== $targetStatus;

        if ($isPostedCancel) {
            $this->cancelPostedDocument(
                document: $apPayment,
                attributes: $validated,
                blockers: [
                    [
                        static fn (ApPayment $payment): bool => ApDisbursementBatchItem::query()
                            ->where('ap_payment_id', $payment->id)
                            ->whereHas('batch', fn ($query) => $query->whereIn('status', ApDisbursementBatch::ACTIVE_STATUSES))
                            ->exists(),
                        __('banking.h2h_payment_in_active_batch'),
                    ],
                ],
                reference: $apPayment->payment_number,
                label: 'Payment',
                reverseJournal: $reverseJournal,
                release: static function (Model $document) use ($syncAllocations): void {
                    /** @var ApPayment $payment */
                    $payment = $document;
                    $syncAllocations->releaseAllocations($payment);
                },
            );

            return (new ApPaymentResource($this->loadResourceRelations($apPayment)))->response();
        }

        $isNewlyConfirmed = ($validated['status'] ?? null) === 'confirmed' && $apPayment->confirmed_at === null;

        if ($isNewlyConfirmed) {
            $validated['confirmed_by'] = Auth::id();
            $validated['confirmed_at'] = now()->toIso8601String();
        }

        if (($validated['status'] ?? null) === 'pending_approval') {
            $validated['approved_by'] = null;
            $validated['approved_at'] = null;
        }

        // B4: dihitung sebelum update() karena setelahnya mata uang tersimpan sudah berubah.
        $currencyChanged = $syncAllocations->currencyChangesWithoutRate($apPayment, $validated);

        DB::transaction(function () use (
            $apPayment,
            $validated,
            $allocations,
            $syncAllocations,
            $postJournal,
            $isNewlyConfirmed,
            $currencyChanged
        ): void {
            $this->updateWithSyncedItems(
                model: $apPayment,
                attributes: $validated,
                items: $allocations,
                payloadResolver: static function (array $attributes): array {
                    return UpdateApPaymentData::fromArray($attributes)->toArray();
                },
                syncItems: function (ApPayment $apPayment, array $allocations) use ($syncAllocations, $validated, $currencyChanged): void {
                    // Blocker #2c: ganti mata uang bersama allocations tanpa kurs -> kurs direset sebelum sync.
                    $syncAllocations->resetRateBeforeSync($apPayment, $validated, $currencyChanged);
                    $syncAllocations->execute($apPayment, $allocations);
                },
                afterCommit: null,
            );

            // Urutan atomik (Blocker #1): FX/snapshot -> konfirmasi alokasi -> jurnal paling akhir.
            if ($allocations === null) {
                // B4: PUT tanpa allocations -> ulang kurs & base, termasuk saat status ikut confirmed.
                $syncAllocations->refreshDocumentFx($apPayment->refresh(), $validated, $currencyChanged);
            }

            if ($allocations === null && $isNewlyConfirmed) {
                // Confirm status-only: validasi ulang alokasi tersimpan, kunci slip, tandai allocated.
                $syncAllocations->confirmStoredAllocations($apPayment->refresh());
            }

            if ($allocations === null && ! $isNewlyConfirmed) {
                // Status-only change (e.g. cancel/void) must still release bill balances counted from this payment.
                $syncAllocations->refreshBills($apPayment->allocations()->pluck('supplier_bill_id'));
            }

            if ($isNewlyConfirmed) {
                $postJournal->execute($apPayment->refresh());
            }
        });

        return (new ApPaymentResource($this->loadResourceRelations($apPayment)))->response();
    }

    public function destroy(ApPayment $apPayment, SyncApPaymentAllocationsAction $syncAllocations): JsonResponse
    {
        $this->abortUnlessBranchInScope($apPayment->branch_id);

        return $this->destroyDraftDocument($apPayment, function () use ($apPayment, $syncAllocations): void {
            DB::transaction(function () use ($apPayment, $syncAllocations): void {
                $billIds = $apPayment->allocations()->pluck('supplier_bill_id');
                $apPayment->delete();
                $syncAllocations->refreshBills($billIds);
            });
        });
    }

    public function export(ExportApPaymentRequest $request, ExportApPaymentsAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function resourceRelations(): array
    {
        return [
            'supplier',
            'branch',
            'fiscalYear',
            'bankAccount',
            'approver',
            'creator',
            'confirmer',
            'allocations.supplierBill',
        ];
    }

    protected function branchReferences(): array
    {
        return ['allocations.*.supplier_bill_id' => SupplierBill::class];
    }

    protected function payloadReferences(): array
    {
        return [
            'supplier_id' => Supplier::class,
            'allocations.*.supplier_bill_id' => SupplierBill::class,
        ];
    }
}
