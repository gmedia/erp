<?php

namespace App\Actions\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Relations\MorphTo;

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

        $records = $originals->get();

        if ($records->isEmpty()) {
            return [];
        }

        $originalIds = $records->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $billIdsForOriginals = $records->pluck('source_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $activeNotesByBill = $this->activeNotesByBill($billIdsForOriginals);
        $activeTotalsByOriginal = $this->activeTotalsByOriginal($originalIds);

        $options = [];

        foreach ($records as $original) {
            try {
                $quote = $this->quote->execute($original, $supplierReturn, $activeNotesByBill, $activeTotalsByOriginal);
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

    /**
     * Nota retur aktif untuk seluruh tagihan sekaligus, dikelompokkan per id tagihan.
     *
     * @param  list<int>  $billIds
     * @return array<int, list<TaxInvoice>>
     */
    private function activeNotesByBill(array $billIds): array
    {
        if ($billIds === []) {
            return [];
        }

        $grouped = [];

        foreach ($billIds as $billId) {
            $grouped[$billId] = [];
        }

        $notes = TaxInvoice::query()
            ->with([
                'replacedTaxInvoice:id,source_id',
                'source' => fn (MorphTo $source) => $source->morphWith([SupplierReturn::class => ['items.goodsReceiptItem']]),
            ])
            ->where('direction', TaxInvoice::DIRECTION_INPUT)
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)
            ->where('source_type', SupplierReturn::class)
            ->where('status', '!=', TaxInvoice::STATUS_CANCELLED)
            ->whereHas('replacedTaxInvoice', fn ($query) => $query
                ->where('source_type', SupplierBill::class)
                ->whereIn('source_id', $billIds))
            ->get();

        foreach ($notes as $note) {
            $replaced = $note->getRelationValue('replacedTaxInvoice');

            if ($replaced instanceof TaxInvoice) {
                $grouped[(int) $replaced->source_id][] = $note;
            }
        }

        return $grouped;
    }

    /**
     * Total DPP/PPN/PPnBM nota retur aktif per faktur asal, dihitung dengan bcmath.
     *
     * @param  list<int>  $originalIds
     * @return array<int, array{dpp: string, ppn: string, ppnbm: string}>
     */
    private function activeTotalsByOriginal(array $originalIds): array
    {
        $totals = [];

        foreach ($originalIds as $id) {
            $totals[$id] = ['dpp' => '0.00', 'ppn' => '0.00', 'ppnbm' => '0.00'];
        }

        if ($originalIds === []) {
            return $totals;
        }

        $notes = TaxInvoice::query()
            ->whereIn('replaced_tax_invoice_id', $originalIds)
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)
            ->where('status', '!=', TaxInvoice::STATUS_CANCELLED)
            ->get(['replaced_tax_invoice_id', 'dpp_idr', 'ppn_idr', 'ppnbm_idr']);

        foreach ($notes as $note) {
            $id = (int) $note->replaced_tax_invoice_id;

            if (! isset($totals[$id])) {
                continue;
            }

            $totals[$id]['dpp'] = bcadd($totals[$id]['dpp'], (string) $note->dpp_idr, 2);
            $totals[$id]['ppn'] = bcadd($totals[$id]['ppn'], (string) $note->ppn_idr, 2);
            $totals[$id]['ppnbm'] = bcadd($totals[$id]['ppnbm'], (string) $note->ppnbm_idr, 2);
        }

        return $totals;
    }
}
