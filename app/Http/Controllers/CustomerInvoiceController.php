<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\CustomerInvoices\DeleteDraftCustomerInvoiceAction;
use App\Actions\CustomerInvoices\ExportCustomerInvoicesAction;
use App\Actions\CustomerInvoices\IndexCustomerInvoicesAction;
use App\Actions\CustomerInvoices\SyncCustomerInvoiceItemsAction;
use App\Actions\CustomerInvoices\SyncCustomerInvoiceTaxLinesAction;
use App\Actions\DocumentEmails\SendBusinessDocumentEmailAction;
use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Actions\Projects\ReleaseProjectBillingFromInvoiceAction;
use App\Actions\SalesOrders\SyncSalesOrderBillingFromInvoiceAction;
use App\DTOs\CustomerInvoices\UpdateCustomerInvoiceData;
use App\Http\Controllers\Concerns\CancelsPostedDocuments;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ManagesDocumentAttachment;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Controllers\Concerns\SendsDocumentEmail;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\CustomerInvoices\ExportCustomerInvoiceRequest;
use App\Http\Requests\CustomerInvoices\IndexCustomerInvoiceRequest;
use App\Http\Requests\CustomerInvoices\StoreCustomerInvoiceRequest;
use App\Http\Requests\CustomerInvoices\UpdateCustomerInvoiceRequest;
use App\Http\Resources\CustomerInvoices\CustomerInvoiceCollection;
use App\Http\Resources\CustomerInvoices\CustomerInvoiceReminderResource;
use App\Http\Resources\CustomerInvoices\CustomerInvoiceResource;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrderItem;
use App\Models\Product;
use App\Models\SalesOrderItem;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerInvoiceController extends Controller
{
    use CancelsPostedDocuments;
    use DeletesOnlyDraftDocuments;
    use LoadsResourceRelations;
    use ManagesDocumentAttachment;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;
    use SendsDocumentEmail;
    use StoresItemsInTransaction;

    public function index(IndexCustomerInvoiceRequest $request, IndexCustomerInvoicesAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $customerInvoices = $action->execute($request, $this->activeCompanyId($request));

        return (new CustomerInvoiceCollection($customerInvoices))->response();
    }

    public function store(
        StoreCustomerInvoiceRequest $request,
        SyncCustomerInvoiceItemsAction $syncItems,
        PostCustomerInvoiceJournalAction $postJournal
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);
        $items = $validated['items'];
        $taxGroupId = StrictPositiveInt::coerce($validated['tax_group_id'] ?? null);
        unset($validated['items'], $validated['tax_group_id']);

        $validated['created_by'] = Auth::id();

        $isSentOnCreate = ($validated['status'] ?? null) === 'sent';

        if ($isSentOnCreate) {
            $validated['sent_by'] = Auth::id();
            $validated['sent_at'] = now()->toIso8601String();
        }

        $customerInvoice = $this->storeWithSyncedItems(
            attributes: $validated,
            items: $items,
            creator: static fn (array $attributes): CustomerInvoice => CustomerInvoice::create($attributes),
            assignDocumentNumber: function (CustomerInvoice $customerInvoice): void {
                $this->assignSequentialDocumentNumber($customerInvoice, 'invoice_number', 'INV');
            },
            syncItems: function (CustomerInvoice $customerInvoice, array $items) use ($syncItems, $taxGroupId): void {
                $syncItems->execute($customerInvoice, $items, $taxGroupId);
            },
            afterCommit: $isSentOnCreate
                ? function (CustomerInvoice $customerInvoice) use ($postJournal): void {
                    $postJournal->execute($customerInvoice->refresh());
                }
            : null,
        );

        return (new CustomerInvoiceResource($this->loadResourceRelations($customerInvoice)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(CustomerInvoice $customerInvoice): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        return (new CustomerInvoiceResource($this->loadResourceRelations($customerInvoice)))->response();
    }

    public function update(
        UpdateCustomerInvoiceRequest $request,
        CustomerInvoice $customerInvoice,
        SyncCustomerInvoiceItemsAction $syncItems,
        SyncCustomerInvoiceTaxLinesAction $syncTaxLines,
        PostCustomerInvoiceJournalAction $postJournal,
        ReverseDocumentJournalAction $reverseJournal,
        SyncSalesOrderBillingFromInvoiceAction $syncBilling,
        ReleaseProjectBillingFromInvoiceAction $releaseProjectBilling,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        // Issue #375 (review #426 butir 5 & 6): invoice yang sudah membawa settlement (paid,
        // partially_paid, overdue) dibatalkan lewat jalur ini walau jurnalnya kosong (data lama),
        // supaya alokasi dilepas. Draft dan sent tanpa jurnal tetap lewat update biasa.
        $isPostedCancel = in_array($validated['status'] ?? null, ['cancelled', 'void'], true)
            && (
                $customerInvoice->journal_entry_id !== null
                || in_array($customerInvoice->status, ['partially_paid', 'paid', 'overdue'], true)
            );

        if ($isPostedCancel) {
            // #2058: SO dikunci lebih dulu, lalu kuantitas faktur ini dilepas. Penolakan di `blockers` membatalkan semuanya.
            $syncBilling->execute($customerInvoice, fn () => $this->cancelPostedDocument(
                document: $customerInvoice,
                attributes: $validated,
                blockers: [
                    [
                        static fn (CustomerInvoice $invoice): bool => $invoice->receiptAllocations()
                            ->whereHas('receipt', fn ($q) => $q->whereIn('status', ['confirmed', 'reconciled']))
                            ->exists(),
                        __('Customer invoice still has active receipt allocations. Remove them before cancelling.'),
                    ],
                    [
                        static fn (CustomerInvoice $invoice): bool => $invoice->creditNotes()
                            ->where('status', 'applied')
                            ->exists(),
                        __('Customer invoice still has applied credit notes. Void them before cancelling.'),
                    ],
                    [
                        // Kolom pada baris yang sudah dikunci: pemakaian yang baru saja di-commit ikut terbaca.
                        static fn (CustomerInvoice $invoice): bool => bccomp((string) $invoice->down_payment_applied, '0', 2) > 0,
                        __('customer_down_payment.invoice_has_active_allocation'),
                    ],
                ],
                reference: $customerInvoice->invoice_number,
                label: 'Invoice',
                reverseJournal: $reverseJournal,
            ));

            return (new CustomerInvoiceResource($this->loadResourceRelations($customerInvoice)))->response();
        }

        $isNewlySent = ($validated['status'] ?? null) === 'sent' && $customerInvoice->sent_at === null;

        if ($isNewlySent) {
            $validated['sent_by'] = Auth::id();
            $validated['sent_at'] = now()->toIso8601String();
        }

        // B4: dihitung sebelum update() karena setelahnya mata uang tersimpan sudah berubah.
        $currencyChanged = $syncItems->currencyChangesWithoutRate($customerInvoice, $validated);

        // Blocker #2b: header, FX, dan jurnal dalam SATU transaksi agar error 422 tidak menyisakan
        // DB ter-commit sebagian. Urutan: update header -> syncItems ATAU refreshHeaderFx -> postJournal.
        DB::transaction(function () use ($customerInvoice, $validated, $items, $syncItems, $syncTaxLines, $postJournal, $isNewlySent, $currencyChanged, $syncBilling, $releaseProjectBilling): void {
            // #2010: baris tertaut yang dikurangi, dibuang, atau dibatalkan mengembalikan kuantitasnya ke pesanan.
            // #2032, #2059: draf yang dibatalkan melepas termin atau jam proyek yang ditagihnya.
            $releaseProjectBilling->execute($customerInvoice, fn () => $syncBilling->execute($customerInvoice, fn () => $this->updateWithSyncedItems(
                model: $customerInvoice,
                attributes: $validated,
                items: $items,
                payloadResolver: static fn (array $attributes): array => UpdateCustomerInvoiceData::fromArray(
                    $attributes
                )->toArray(),
                syncItems: function (CustomerInvoice $customerInvoice, array $items) use ($syncItems, $validated, $currencyChanged): void {
                    $syncItems->resetRateBeforeSync($customerInvoice, $validated, $currencyChanged);
                    $syncItems->execute($customerInvoice, $items);
                },
                afterCommit: null,
            )));

            // B4 + Blocker #2a: PUT tanpa items (termasuk saat status ikut sent) -> ulang kurs & base_*.
            if ($items === null) {
                $syncItems->refreshHeaderFx($customerInvoice->refresh(), $validated, $currencyChanged);
            }

            if ($isNewlySent) {
                $syncTaxLines->repairOrphans($customerInvoice->refresh());
                $customerInvoice->update(['amount_due' => $customerInvoice->outstandingAmountDue()]);
                $postJournal->execute($customerInvoice->refresh());
            }
        });

        return (new CustomerInvoiceResource($this->loadResourceRelations($customerInvoice)))->response();
    }

    public function destroy(CustomerInvoice $customerInvoice, DeleteDraftCustomerInvoiceAction $deleteDraft): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        return $this->destroyDraftDocument(
            $customerInvoice,
            static fn () => $deleteDraft->execute($customerInvoice),
        );
    }

    public function pdf(Request $request, CustomerInvoice $customerInvoice, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        return $this->documentPdfResponse($request, $action->execute($customerInvoice));
    }

    public function sendEmail(Request $request, CustomerInvoice $customerInvoice, SendBusinessDocumentEmailAction $action): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        return $this->documentEmailResponse($request, $customerInvoice, $action);
    }

    /**
     * Riwayat pengingat tagihan otomatis (#2248), terbaru lebih dulu.
     */
    public function reminders(CustomerInvoice $customerInvoice): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerInvoice->branch_id);

        return CustomerInvoiceReminderResource::collection(
            $customerInvoice->reminders()->latest('id')->get(),
        )->response();
    }

    public function storeAttachment(Request $request, CustomerInvoice $customerInvoice): JsonResponse
    {
        return $this->storeDocumentAttachment($request, $customerInvoice);
    }

    public function downloadAttachment(CustomerInvoice $customerInvoice): StreamedResponse
    {
        return $this->downloadDocumentAttachment($customerInvoice);
    }

    public function destroyAttachment(CustomerInvoice $customerInvoice): JsonResponse
    {
        return $this->destroyDocumentAttachment($customerInvoice);
    }

    public function export(ExportCustomerInvoiceRequest $request, ExportCustomerInvoicesAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function resourceRelations(): array
    {
        return [
            'customer', 'branch', 'department', 'fiscalYear', 'creator', 'sender',
            'items.product', 'items.account', 'items.unit', 'items.taxRule',
        ];
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'tax_group_id' => TaxGroup::class,
            'items.*.product_id' => Product::class,
            'items.*.sales_order_item_id' => SalesOrderItem::class,
            'items.*.delivery_order_item_id' => DeliveryOrderItem::class,
            'items.*.tax_rule_id' => TaxRule::class,
        ];
    }
}
