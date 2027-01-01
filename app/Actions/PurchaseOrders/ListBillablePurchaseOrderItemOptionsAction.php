<?php

namespace App\Actions\PurchaseOrders;

use App\Actions\Portal\Vendor\VendorPortalQueryAction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturnItem;
use Illuminate\Support\Collection;

/**
 * Opsi baris PO untuk tagihan pemasok (#1960).
 *
 * Berbeda dari opsi penerimaan barang: baris yang sudah diterima penuh justru yang siap ditagih,
 * sehingga sisa dihitung dari kuantitas yang belum ditagih, bukan yang belum diterima.
 */
class ListBillablePurchaseOrderItemOptionsAction
{
    /**
     * @return Collection<int, array{id: int, product_id: int, product_name: string, unit_id: int, unit_name: string, unit_price: string, discount_percent: string, tax_percent: string, tax_rule_id: int|null, tax_rule_code: string|null, tax_rule_name: string|null, dpp_multiplier_snapshot: string|null, quantity: string, quantity_received: string, remaining_quantity: string}>
     */
    public function execute(
        PurchaseOrder $purchaseOrder,
        ?string $search = null,
        ?int $currentLineId = null,
        ?int $editingSupplierBillId = null,
    ): Collection {
        $lines = PurchaseOrderItem::query()
            ->where('purchase_order_id', $purchaseOrder->id)
            ->when($search !== null && $search !== '', fn ($query) => $query->whereHas(
                'product',
                fn ($productQuery) => $productQuery->where('name', 'like', '%' . $search . '%'),
            ))
            ->with([
                'product:id,name,type',
                'unit:id,name',
                'taxRule:id,code,name,rate_percent,dpp_multiplier',
            ])
            ->orderBy('id')
            ->get();

        /** @var list<int> $lineIds */
        $lineIds = $lines->pluck('id')->all();
        $billedByLine = $this->billedQuantityByLine($lineIds, $editingSupplierBillId);
        $returnedByLine = $this->returnedQuantityByLine($lineIds);
        $options = [];

        foreach ($lines as $line) {
            $billed = $billedByLine[$line->id] ?? '0';
            $unbilled = $this->positive(bcsub((string) $line->quantity, $billed, 4));

            // Baris yang sudah ditagih penuh hanya ditawarkan untuk item yang sedang diedit.
            if (bccomp($unbilled, '0', 4) === 0 && $line->id !== $currentLineId) {
                continue;
            }

            $options[] = [
                'id' => $line->id,
                'product_id' => $line->product_id,
                'product_name' => $line->product->name,
                'unit_id' => $line->unit_id,
                'unit_name' => $line->unit->name,
                'unit_price' => (string) $line->unit_price,
                'discount_percent' => (string) $line->discount_percent,
                'tax_percent' => (string) $line->tax_percent,
                'tax_rule_id' => $line->tax_rule_id,
                'tax_rule_code' => $line->taxRule?->code,
                'tax_rule_name' => $line->taxRule?->name,
                'dpp_multiplier_snapshot' => $line->dpp_multiplier_snapshot === null ? null : (string) $line->dpp_multiplier_snapshot,
                'quantity' => (string) $line->quantity,
                'quantity_received' => (string) $line->quantity_received,
                'remaining_quantity' => $this->trimZeros(
                    $line->product->isStockable()
                        ? $this->billableStock($line, $unbilled, $billed, $returnedByLine[$line->id] ?? '0')
                        : $unbilled,
                ),
            ];
        }

        return collect($options);
    }

    /**
     * Barang stok hanya bisa ditagih sebanyak yang diterima bersih (setelah retur), sama dengan
     * batas yang dipakai 3-way match. Baris yang belum diterima tetap tampil dengan sisa 0.
     */
    private function billableStock(PurchaseOrderItem $line, string $unbilled, string $billed, string $returned): string
    {
        $netReceived = bcsub((string) $line->quantity_received, $returned, 4);
        $receivedUnbilled = $this->positive(bcsub($netReceived, $billed, 4));

        return bccomp($receivedUnbilled, $unbilled, 4) < 0 ? $receivedUnbilled : $unbilled;
    }

    /**
     * Draft ikut dihitung agar dua draft tidak menagih kuantitas yang sama.
     *
     * @param  list<int>  $lineIds
     * @return array<int, string>
     */
    private function billedQuantityByLine(array $lineIds, ?int $editingSupplierBillId): array
    {
        return SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->whereIn('supplier_bill_items.purchase_order_item_id', $lineIds)
            ->whereNotIn('supplier_bills.status', VendorPortalQueryAction::BILL_VOID_STATUSES)
            ->when($editingSupplierBillId !== null, fn ($query) => $query->where('supplier_bills.id', '!=', $editingSupplierBillId))
            ->groupBy('supplier_bill_items.purchase_order_item_id')
            ->selectRaw('supplier_bill_items.purchase_order_item_id AS line_id, SUM(supplier_bill_items.quantity) AS total')
            ->pluck('total', 'line_id')
            ->map(static fn (mixed $total): string => (string) $total)
            ->all();
    }

    /**
     * @param  list<int>  $lineIds
     * @return array<int, string>
     */
    private function returnedQuantityByLine(array $lineIds): array
    {
        return SupplierReturnItem::query()
            ->join('supplier_returns', 'supplier_returns.id', '=', 'supplier_return_items.supplier_return_id')
            ->join('goods_receipt_items', 'goods_receipt_items.id', '=', 'supplier_return_items.goods_receipt_item_id')
            ->whereIn('goods_receipt_items.purchase_order_item_id', $lineIds)
            ->where('supplier_returns.status', 'confirmed')
            ->groupBy('goods_receipt_items.purchase_order_item_id')
            ->selectRaw('goods_receipt_items.purchase_order_item_id AS line_id, SUM(supplier_return_items.quantity_returned) AS total')
            ->pluck('total', 'line_id')
            ->map(static fn (mixed $total): string => (string) $total)
            ->all();
    }

    private function positive(string $value): string
    {
        return bccomp($value, '0', 4) < 0 ? '0.0000' : $value;
    }

    private function trimZeros(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.');
    }
}
