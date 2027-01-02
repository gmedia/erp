<?php

namespace App\Actions\Portal\Vendor;

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\FiscalYear;
use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\TaxRule;
use App\Models\Warehouse;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Services\Tax\PurchaseLineTaxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Portal\PortalMoney;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Pengajuan tagihan vendor dari portal (T5B-PR4, #1295).
 *
 * Keamanan & akuntansi:
 * - PO wajib milik `(company_id, supplier_id)` akun portal; ID milik vendor lain -> 404.
 * - Tagihan selalu dibuat `draft` tanpa jurnal GL. Posting hanya terjadi setelah staf AP internal
 *   memverifikasi dan mengonfirmasi (Segregation of Duties).
 * - Kuantitas/harga per baris divalidasi terhadap baris PO memakai BCMath, termasuk sisa kuantitas
 *   yang belum ditagih oleh dokumen non-void.
 * - Lampiran wajib berupa token chunk upload milik akun portal; promosi berkas berjalan di dalam
 *   transaksi bisnis yang sama sehingga rollback mengembalikan token dan tidak meninggalkan berkas
 *   permanen yatim.
 */
class SubmitVendorBillAction
{
    public const ATTACHMENT_PURPOSE = 'vendor_portal_bill_attachment';

    public function __construct(
        private readonly PromoteChunkedUploadAction $promoteUpload,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly DocumentFxSnapshotService $fxSnapshot,
        private readonly PurchaseLineTaxCalculator $purchaseLineTax,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PortalAccount $account, array $data): SupplierBill
    {
        return TransactionRetrier::run(function () use ($account, $data): SupplierBill {
            $purchaseOrder = $this->resolvePurchaseOrder($account, (int) $data['purchase_order_id']);
            $billDate = Carbon::parse((string) $data['bill_date'])->startOfDay();
            $dueDate = Carbon::parse((string) $data['due_date'])->startOfDay();

            // Kunci baris supplier SEBELUM pemeriksaan duplikat: dua pengajuan paralel supplier yang
            // sama (walau beda PO) harus antre di baris supplier agar tidak lolos bersamaan.
            Supplier::query()
                ->where('company_id', (int) $account->company_id)
                ->whereKey((int) $account->supplier_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertInvoiceNumberAvailable($account, (string) $data['supplier_invoice_number']);

            $branchId = Warehouse::query()->whereKey($purchaseOrder->warehouse_id)->value('branch_id');

            // Cabang gudang PO wajib milik perusahaan akun portal (bukan hanya ada).
            if (
                $branchId === null
                || ! Branch::query()
                    ->whereKey((int) $branchId)
                    ->where('company_id', (int) $account->company_id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'purchase_order_id' => __('portal.branch_not_found'),
                ]);
            }

            $fiscalYear = FiscalYear::query()
                ->where('start_date', '<=', $billDate->toDateString())
                ->where('end_date', '>=', $billDate->toDateString())
                ->where('status', 'open')
                ->first();

            if ($fiscalYear === null) {
                throw ValidationException::withMessages([
                    'bill_date' => __('portal.fiscal_year_not_found'),
                ]);
            }

            $accountId = $this->resolveControlAccount
                ->execute(PostGoodsReceiptJournalAction::INVENTORY_ACCOUNT_CODE, $billDate->toDateString())
                ->id;

            $lines = $this->buildLines($purchaseOrder, (array) $data['items'], $accountId);
            $totals = $this->calculateTotals($lines['lines'], $lines['summaries'], $lines['has_tax_rule']);

            // Nomor dokumen dialokasikan SEBELUM promosi berkas: retry 1062 (indeks nomor dokumen)
            // mengulang seluruh transaksi tanpa meninggalkan berkas permanen yatim.
            $billNumber = $this->nextBillNumber();

            $upload = $this->resolveAttachmentUpload($account, (string) $data['attachment_upload_id']);
            $attachmentPath = $this->promoteUpload->execute((string) $upload->id, self::ATTACHMENT_PURPOSE);

            $bill = SupplierBill::query()->create([
                'bill_number' => $billNumber,
                'company_id' => (int) $account->company_id,
                'supplier_id' => (int) $account->supplier_id,
                'branch_id' => (int) $branchId,
                'fiscal_year_id' => (int) $fiscalYear->id,
                'purchase_order_id' => (int) $purchaseOrder->id,
                'supplier_invoice_number' => (string) $data['supplier_invoice_number'],
                'supplier_invoice_date' => $data['supplier_invoice_date'] ?? null,
                'bill_date' => $billDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'payment_terms' => $data['payment_terms'] ?? $purchaseOrder->payment_terms,
                'currency' => (string) $purchaseOrder->currency,
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax_amount'],
                'discount_amount' => $totals['discount_amount'],
                'grand_total' => $totals['grand_total'],
                // PSAK 10: kurs & base_* di-snapshot pada `bill_date`, bukan menyalin kurs `order_date`
                // PO. Base_* null memutus posting/kansel back-office dan rekonsiliasi PPh.
                ...$this->fxSnapshot->invoiceTotals(
                    (string) $purchaseOrder->currency,
                    $billDate->toDateString(),
                    (int) $branchId,
                    (int) $account->company_id,
                    null,
                    $totals['subtotal'],
                    $totals['tax_amount'],
                    $totals['grand_total'],
                ),
                'amount_paid' => '0.00',
                'amount_due' => '0.00',
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'attachment_path' => $attachmentPath,
                'attachment_original_name' => (string) $upload->original_name,
                'journal_entry_id' => null,
                'created_by' => null,
                'portal_account_id' => (int) $account->id,
            ]);

            foreach ($lines['lines'] as $line) {
                $bill->items()->create($line['attributes']);
            }

            return $bill->refresh()->load([
                'purchaseOrder:id,ulid,po_number',
                'items.product:id,name',
                'items.purchaseOrderItem:id,quantity,unit_price',
            ]);
        });
    }

    /**
     * Nomor tagihan berurutan `BILL-{YYYY}-{000001}`, pola sama dengan
     * `StoresItemsInTransaction::assignSequentialDocumentNumber()` tanpa instance model.
     */
    private function nextBillNumber(): string
    {
        $yearPrefix = 'BILL-' . now()->format('Y') . '-';

        $lastSequence = SupplierBill::query()
            ->where('bill_number', 'like', $yearPrefix . '%')
            ->pluck('bill_number')
            ->map(fn (mixed $value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0;

        return $yearPrefix . str_pad((string) ($lastSequence + 1), 6, '0', STR_PAD_LEFT);
    }

    private function resolvePurchaseOrder(PortalAccount $account, int $purchaseOrderId): PurchaseOrder
    {
        $purchaseOrder = PurchaseOrder::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->whereKey($purchaseOrderId)
            ->lockForUpdate()
            ->firstOrFail();

        if (! in_array($purchaseOrder->status, VendorPortalQueryAction::PO_BILLABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'purchase_order_id' => __('portal.purchase_order_not_billable'),
            ]);
        }

        return $purchaseOrder;
    }

    private function assertInvoiceNumberAvailable(PortalAccount $account, string $invoiceNumber): void
    {
        $exists = SupplierBill::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->where('supplier_invoice_number', $invoiceNumber)
            ->whereNotIn('status', VendorPortalQueryAction::BILL_VOID_STATUSES)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'supplier_invoice_number' => __('portal.bill_duplicate_invoice'),
            ]);
        }
    }

    private function resolveAttachmentUpload(PortalAccount $account, string $uploadId): ChunkedUpload
    {
        return ChunkedUpload::query()
            ->whereKey($uploadId)
            ->where('portal_account_id', (int) $account->id)
            ->where('company_id', (int) $account->company_id)
            ->where('purpose', self::ATTACHMENT_PURPOSE)
            ->firstOrFail();
    }

    /**
     * Snapshot aturan pajak baris PO diwariskan ke baris tagihan (konsisten #2280): kuantitas dan
     * harga yang ditagih dihitung ulang dengan `PurchaseLineTaxCalculator`, bukan menyalin nominal
     * PO penuh. Draf portal tidak membentuk `tax_document_lines`; snapshot baris adalah sumber U6.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{
     *     lines: list<array{attributes: array<string, mixed>, quantity: string, unit_price: string, discount_percent: string, tax_percent: string, line_total: string, gross: string, discount_amount: string, tax_amount: string}>,
     *     summaries: list<array{subtotal_contribution: string, discount_amount: string, tax_amount: string, line_total: string}>,
     *     has_tax_rule: bool
     * }
     */
    private function buildLines(PurchaseOrder $purchaseOrder, array $items, int $accountId): array
    {
        /** @var array<int, PurchaseOrderItem> $purchaseOrderItems */
        $purchaseOrderItems = $purchaseOrder->items()->with(['product:id,name', 'taxRule'])->get()->keyBy('id')->all();
        $seen = [];
        $lines = [];
        $summaries = [];
        $hasTaxRule = false;

        foreach ($items as $index => $item) {
            $purchaseOrderItemId = (int) $item['purchase_order_item_id'];

            if (isset($seen[$purchaseOrderItemId])) {
                throw ValidationException::withMessages([
                    "items.{$index}.purchase_order_item_id" => __('portal.bill_item_duplicate'),
                ]);
            }

            $seen[$purchaseOrderItemId] = true;

            $purchaseOrderItem = $purchaseOrderItems[$purchaseOrderItemId] ?? null;

            if ($purchaseOrderItem === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.purchase_order_item_id" => __('portal.bill_item_not_in_purchase_order'),
                ]);
            }

            $quantity = PortalMoney::normalize($item['quantity']);
            $unitPrice = PortalMoney::normalize($item['unit_price']);
            $discountPercent = PortalMoney::normalize($item['discount_percent'] ?? '0');
            $taxPercent = PortalMoney::normalize($item['tax_percent'] ?? '0');

            if (! PortalMoney::isPositive($quantity)) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => __('portal.bill_item_quantity_invalid'),
                ]);
            }

            $remaining = $this->remainingQuantity($purchaseOrderItem);

            if (bccomp($quantity, $remaining, 4) === 1) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => __('portal.bill_item_quantity_exceeded'),
                ]);
            }

            if (bccomp($unitPrice, (string) $purchaseOrderItem->unit_price, 2) === 1) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_price" => __('portal.bill_item_price_exceeded'),
                ]);
            }

            $gross = bcmul($quantity, $unitPrice, 8);
            $discountAmount = bcdiv(bcmul($gross, $discountPercent, 8), '100', 8);
            $taxRule = $purchaseOrderItem->tax_rule_id !== null ? $purchaseOrderItem->taxRule : null;

            if ($taxRule instanceof TaxRule) {
                $hasTaxRule = true;
                $taxCalc = $this->purchaseLineTax->calculate(
                    $quantity,
                    $unitPrice,
                    $discountPercent,
                    $taxRule,
                    $purchaseOrderItem->dpp_multiplier_snapshot !== null
                        ? (string) $purchaseOrderItem->dpp_multiplier_snapshot
                        : null,
                );
                $lineTotal = $taxCalc['line_total'];
                $lineTaxAmount = $taxCalc['tax_amount'];
                $snapshotTaxAmount = $taxCalc['tax_amount'];
                $taxPercent = $taxCalc['tax_percent'];
                $taxRuleId = $taxCalc['tax_rule_id'];
                $dppMultiplierSnapshot = $taxCalc['dpp_multiplier_snapshot'];
                $dppAmount = $taxCalc['dpp_amount'];
                $summaries[] = [
                    'subtotal_contribution' => $taxCalc['subtotal_contribution'],
                    'discount_amount' => $taxCalc['discount_amount'],
                    'tax_amount' => $taxCalc['tax_amount'],
                    'line_total' => $taxCalc['line_total'],
                ];
            } else {
                $net = bcsub($gross, $discountAmount, 8);
                $taxFactor = bcadd('1', bcdiv($taxPercent, '100', 8), 8);
                $lineTotal = PortalMoney::round(bcmul($net, $taxFactor, 8));
                $lineTaxAmount = PortalMoney::round(bcmul($net, bcdiv($taxPercent, '100', 8), 8));
                $snapshotTaxAmount = null;
                $taxRuleId = null;
                $dppMultiplierSnapshot = null;
                $dppAmount = null;
                $summaries[] = $this->purchaseLineTax->summarizeLegacyLine(
                    $quantity,
                    $unitPrice,
                    $discountPercent,
                    $lineTotal,
                );
            }

            $lines[] = [
                'quantity' => PortalMoney::round($quantity),
                'unit_price' => PortalMoney::round($unitPrice),
                'discount_percent' => PortalMoney::round($discountPercent),
                'tax_percent' => PortalMoney::round($taxPercent),
                'line_total' => $lineTotal,
                'gross' => PortalMoney::round($gross),
                'discount_amount' => PortalMoney::round($discountAmount),
                'tax_amount' => $lineTaxAmount,
                'attributes' => [
                    'purchase_order_item_id' => (int) $purchaseOrderItem->id,
                    'product_id' => $purchaseOrderItem->product_id,
                    'account_id' => $accountId,
                    'description' => $item['description'] ?? $purchaseOrderItem->product->name,
                    'quantity' => PortalMoney::round($quantity),
                    'unit_price' => PortalMoney::round($unitPrice),
                    'discount_percent' => PortalMoney::round($discountPercent),
                    'tax_percent' => PortalMoney::round($taxPercent),
                    'tax_rule_id' => $taxRuleId,
                    'dpp_multiplier_snapshot' => $dppMultiplierSnapshot,
                    'dpp_amount' => $dppAmount,
                    'tax_amount' => $snapshotTaxAmount,
                    'line_total' => $lineTotal,
                    'notes' => $item['notes'] ?? null,
                ],
            ];
        }

        return [
            'lines' => $lines,
            'summaries' => $summaries,
            'has_tax_rule' => $hasTaxRule,
        ];
    }

    /**
     * Sisa kuantitas PO yang belum ditagih dokumen non-void (BCMath, tanpa float).
     */
    private function remainingQuantity(PurchaseOrderItem $purchaseOrderItem): string
    {
        $alreadyBilled = SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->where('supplier_bill_items.purchase_order_item_id', (int) $purchaseOrderItem->id)
            ->whereNotIn('supplier_bills.status', VendorPortalQueryAction::BILL_VOID_STATUSES)
            ->pluck('supplier_bill_items.quantity')
            ->reduce(
                static fn (string $carry, mixed $quantity): string => bcadd($carry, (string) $quantity, 4),
                '0',
            );

        return bcsub((string) $purchaseOrderItem->quantity, $alreadyBilled, 4);
    }

    /**
     * @param  list<array{attributes: array<string, mixed>, quantity: string, unit_price: string, discount_percent: string, tax_percent: string, line_total: string, gross: string, discount_amount: string, tax_amount: string}>  $lines
     * @param  list<array{subtotal_contribution: string, discount_amount: string, tax_amount: string, line_total: string}>  $summaries
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function calculateTotals(array $lines, array $summaries, bool $hasTaxRule): array
    {
        if ($hasTaxRule) {
            return $this->purchaseLineTax->sumHeaderTotals($summaries);
        }

        $subtotal = '0.00';
        $discount = '0.00';
        $tax = '0.00';
        $grandTotal = '0.00';

        foreach ($lines as $line) {
            $subtotal = PortalMoney::add($subtotal, $line['gross']);
            $discount = PortalMoney::add($discount, $line['discount_amount']);
            $tax = PortalMoney::add($tax, $line['tax_amount']);
            $grandTotal = PortalMoney::add($grandTotal, $line['line_total']);
        }

        // Penyeimbang pembulatan per komponen, konsisten dengan dokumen internal.
        $balance = bcsub(bcadd(bcsub($grandTotal, $subtotal, 2), $discount, 2), $tax, 2);

        if (PortalMoney::compare($balance, '0') !== 0) {
            $taxAfter = PortalMoney::add($tax, $balance);
            $discountAfter = PortalMoney::sub($discount, $balance);

            if (PortalMoney::isPositive($tax) && PortalMoney::compare($taxAfter, '0') !== -1) {
                $tax = $taxAfter;
            } elseif (PortalMoney::isPositive($discount) && PortalMoney::compare($discountAfter, '0') !== -1) {
                $discount = $discountAfter;
            } else {
                $subtotal = PortalMoney::add(PortalMoney::sub($grandTotal, $tax), $discount);
            }
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grandTotal,
        ];
    }
}
