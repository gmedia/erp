<?php

namespace App\Actions\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use App\Support\Company\CompanyQueryScope;

/**
 * Faktur Pajak masukan yang bisa menjadi dasar nota retur sebuah retur pemasok, lengkap dengan DPP dan PPN-nya.
 * Faktur yang tidak lolos syarat {@see QuotePurchaseNotaReturAction} tidak ditampilkan.
 */
class ListPurchaseNotaReturOriginalsAction
{
    public function __construct(
        private readonly QuotePurchaseNotaReturAction $quote,
    ) {}

    /**
     * @return list<array{id: int, tax_invoice_number: string, tax_date: string, bill_number: string|null, dpp_idr: string, ppn_idr: string}>
     */
    public function execute(SupplierReturn $supplierReturn, int $companyId, ?int $branchId): array
    {
        $receiptItems = $supplierReturn->loadMissing('items.goodsReceiptItem')->items->pluck('goodsReceiptItem')->filter();

        $billIds = SupplierBillItem::query()
            ->select('supplier_bill_id')
            ->where(fn ($query) => $query
                ->whereIn('goods_receipt_item_id', $receiptItems->pluck('id'))
                ->orWhereIn('purchase_order_item_id', $receiptItems->pluck('purchase_order_item_id')->filter()));

        $originals = TaxInvoice::query()
            ->with('source.items')
            ->where('direction', TaxInvoice::DIRECTION_INPUT)
            ->whereIn('document_kind', QuotePurchaseNotaReturAction::ORIGINAL_KINDS)
            ->whereIn('status', QuotePurchaseNotaReturAction::ORIGINAL_STATUSES)
            ->where('source_type', SupplierBill::class)
            ->whereIn('source_id', $billIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->orderByDesc('tax_date')
            ->orderByDesc('id');
        CompanyQueryScope::apply($originals, $companyId);

        $options = [];

        foreach ($originals->get() as $original) {
            try {
                $quote = $this->quote->execute($original, $supplierReturn);
            } catch (ApiErrorException) {
                continue;
            }

            /** @var SupplierBill $bill */
            $bill = $original->source;
            $options[] = [
                'id' => $original->id,
                'tax_invoice_number' => $original->tax_invoice_number,
                'tax_date' => $original->tax_date->toDateString(),
                'bill_number' => $bill->bill_number,
                'dpp_idr' => $quote['dpp'],
                'ppn_idr' => $quote['ppn'],
            ];
        }

        return $options;
    }
}
