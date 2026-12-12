<?php

namespace App\Actions\SupplierBills;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Models\SupplierBill;
use App\Support\Projects\ProjectCostTagGuard;

class SyncSupplierBillItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;
    use SnapshotsDocumentFx;

    public function execute(SupplierBill $supplierBill, array $items): void
    {
        // T4C-PR3a (#1105): tag proyek per item (opsional), satu perusahaan dengan tagihan.
        $supplierBill->loadMissing('branch:id,company_id');
        $billCompanyId = $supplierBill->branch->company_id ?? $supplierBill->company_id;
        ProjectCostTagGuard::assertLines(
            $items,
            $billCompanyId !== null ? (int) $billCompanyId : null,
            'items',
            (int) $supplierBill->branch_id,
        );

        $normalized = $this->recreateItems($supplierBill->items(), $items, function (array $item): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $taxPercent = (float) ($item['tax_percent'] ?? 0);

            return [
                'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null,
                'account_id' => (int) $item['account_id'],
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'tax_percent' => $taxPercent,
                'line_total' => $this->calculateLineTotal($quantity, $unitPrice, $discountPercent, $taxPercent),
                'goods_receipt_item_id' => $item['goods_receipt_item_id'] ?? null,
                // Tautan baris PO (tagihan vendor, #1295) wajib ikut tersimpan saat staf AP
                // menyunting/mengonfirmasi; tanpa ini sisa kuantitas PO kembali penuh (tagih ganda).
                'purchase_order_item_id' => $item['purchase_order_item_id'] ?? null,
                'project_id' => $item['project_id'] ?? null,
                'project_task_id' => ($item['project_id'] ?? null) !== null ? ($item['project_task_id'] ?? null) : null,
                'notes' => $item['notes'] ?? null,
            ];
        });

        $totals = $this->calculateHeaderTotals($normalized);

        $supplierBill->update(array_merge($totals, [
            'amount_due' => (string) ((float) $totals['grand_total'] - (float) $supplierBill->amount_paid),
        ], $this->fxSnapshot(
            $supplierBill,
            $totals['subtotal'],
            $totals['tax_amount'],
            $totals['grand_total'],
            'bill_date',
        )));
    }

    /**
     * Draft PUT tanpa items: kurs & base_* dihitung ulang dari total tersimpan (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshHeaderFx(SupplierBill $supplierBill, array $changes, bool $currencyChanged): void
    {
        $this->refreshInvoiceLikeFx($supplierBill, $changes, 'bill_date', $currencyChanged);
    }
}
