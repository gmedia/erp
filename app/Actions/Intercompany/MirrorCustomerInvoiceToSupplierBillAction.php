<?php

namespace App\Actions\Intercompany;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Intercompany\Concerns\RecordsAutoDocLinks;
use App\Models\CustomerInvoice;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Services\Currency\DocumentFxSnapshotService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Mirror Customer Invoice milik perusahaan seller menjadi DRAFT Supplier Bill di perusahaan buyer (#2310).
 *
 * - Hanya draft: tanpa konfirmasi, tanpa posting jurnal, tanpa menyentuh kolom tax snapshot #2280.
 * - Idempoten: kunci baris invoice + unique index (source_type, source_id, target_type) mencegah
 *   tagihan ganda; pemanggilan ulang dijawab 409 `intercompany_auto_doc.already_mirrored`.
 * - Nilai baris & total disalin apa adanya (decimal string BCMath) agar paritas dengan invoice terjaga.
 */
class MirrorCustomerInvoiceToSupplierBillAction
{
    use RecordsAutoDocLinks;

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly DocumentFxSnapshotService $fxSnapshot,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(IntercompanyAutoDocRule $rule, CustomerInvoice $customerInvoice, ?int $userId): array
    {
        try {
            return DB::transaction(function () use ($rule, $customerInvoice, $userId): array {
                /** @var CustomerInvoice $invoice */
                $invoice = CustomerInvoice::query()
                    ->with(['items.product:id,name'])
                    ->whereKey($customerInvoice->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertNotMirrored(
                    IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE,
                    (int) $invoice->id,
                    IntercompanyAutoDocLink::TARGET_SUPPLIER_BILL,
                );
                $this->assertSourceStatusMirrorable($invoice->status, ['draft', 'cancelled', 'void']);

                /** @var IntercompanyAutoDocRule $lockedRule */
                $lockedRule = IntercompanyAutoDocRule::query()->whereKey($rule->id)->firstOrFail();
                $buyerCompanyId = (int) $lockedRule->buyer_company_id;
                $branchId = $this->resolveTargetBranchId(
                    $lockedRule->buyer_branch_id !== null ? (int) $lockedRule->buyer_branch_id : null,
                    $buyerCompanyId,
                    'intercompany_auto_doc.buyer_branch_required',
                );

                $this->assertItemsVisibleToCompany($invoice->items, $buyerCompanyId);

                $billDate = $invoice->invoice_date;
                $dueDate = $invoice->due_date;
                $currency = strtoupper((string) ($invoice->currency ?: 'IDR'));
                $subtotal = $this->money($invoice->subtotal);
                $discount = $this->money($invoice->discount_amount);
                $tax = $this->money($invoice->tax_amount);
                $grandTotal = $this->money($invoice->grand_total);

                $billNumber = $this->numbers->execute(
                    documentType: 'supplier_bill',
                    prefix: 'BILL',
                    branchId: $branchId,
                    date: $billDate,
                    companyId: $buyerCompanyId,
                    existingModel: SupplierBill::class,
                    numberColumn: 'bill_number',
                );

                $bill = SupplierBill::query()->create([
                    'bill_number' => $billNumber,
                    'company_id' => $buyerCompanyId,
                    'supplier_id' => (int) $lockedRule->buyer_supplier_id,
                    'branch_id' => $branchId,
                    'fiscal_year_id' => (int) $invoice->fiscal_year_id,
                    'purchase_order_id' => null,
                    'goods_receipt_id' => null,
                    'supplier_invoice_number' => $invoice->invoice_number,
                    'supplier_invoice_date' => $billDate->toDateString(),
                    'bill_date' => $billDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'payment_terms' => $invoice->payment_terms,
                    'currency' => $currency,
                    'subtotal' => $subtotal,
                    'tax_amount' => $tax,
                    'discount_amount' => $discount,
                    'grand_total' => $grandTotal,
                    'amount_paid' => '0.00',
                    'withholding_tax_amount' => '0.00',
                    'amount_due' => '0.00',
                    'status' => 'draft',
                    'is_opening_balance' => false,
                    'notes' => $invoice->notes,
                    'journal_entry_id' => null,
                    'created_by' => $userId,
                    'confirmed_by' => null,
                    'confirmed_at' => null,
                    ...$this->fxSnapshot->invoiceTotals(
                        $currency,
                        $billDate->toDateString(),
                        $branchId,
                        $buyerCompanyId,
                        null,
                        $subtotal,
                        $tax,
                        $grandTotal,
                    ),
                ]);

                foreach ($invoice->items->sortBy('id')->values() as $item) {
                    SupplierBillItem::query()->create([
                        'supplier_bill_id' => $bill->id,
                        'product_id' => $item->product_id,
                        'account_id' => $item->account_id,
                        'description' => $item->description,
                        'quantity' => $this->money($item->quantity),
                        'unit_price' => $this->money($item->unit_price),
                        'discount_percent' => $this->money($item->discount_percent),
                        'tax_percent' => $this->money($item->tax_percent),
                        'line_total' => $this->money($item->line_total),
                        'notes' => $item->notes,
                    ]);
                }

                $link = $this->recordLink(
                    $lockedRule,
                    IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE,
                    (int) $invoice->id,
                    (int) $lockedRule->seller_company_id,
                    IntercompanyAutoDocLink::TARGET_SUPPLIER_BILL,
                    (int) $bill->id,
                    $buyerCompanyId,
                    $userId,
                );

                return $this->mirrorResponse(
                    $link,
                    IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE,
                    (string) $invoice->ulid,
                    $invoice->invoice_number,
                    $bill->refresh(),
                    'bill_number',
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = IntercompanyAutoDocLink::query()
                ->where('source_type', IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE)
                ->where('source_id', (int) $customerInvoice->id)
                ->where('target_type', IntercompanyAutoDocLink::TARGET_SUPPLIER_BILL)
                ->first();

            if ($existing !== null) {
                throw $this->alreadyMirroredException($existing);
            }

            throw $exception;
        }
    }
}
