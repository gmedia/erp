<?php

namespace App\Actions\Tax;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\TaxDocumentLine;
use App\Models\TaxRule;
use App\Services\Tax\TaxCalculatorService;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Menyinkronkan rincian pajak (tax_document_lines) suatu dokumen dari aturan pajak aktif.
 *
 * Replace atomik dalam satu transaksi: baris lama dihapus lalu dibuat ulang. Kolom header
 * `tax_amount` dokumen diset ke jumlah tax_amount baris non-withholding (blueprint §4.1).
 * Dokumen tanpa baris pajak tetap memakai `tax_amount` v1.4.0 (tidak disentuh di sini).
 */
class SyncDocumentTaxLinesAction
{
    public function __construct(
        private TaxRuleLookupService $taxRuleLookup,
        private TaxCalculatorService $taxCalculator,
    ) {}

    /**
     * @return EloquentCollection<int, TaxDocumentLine>
     */
    public function execute(
        PurchaseOrder|SupplierBill|CustomerInvoice|CreditNote $document,
        int $taxGroupId,
        ?string $taxDate = null,
        float|int|string $taxExchangeRate = 1,
    ): EloquentCollection {
        $date = $taxDate ?? $this->documentDate($document);

        return DB::transaction(function () use ($document, $taxGroupId, $date, $taxExchangeRate): EloquentCollection {
            $rules = $this->taxRuleLookup->activeRulesFor($taxGroupId, $date);
            /** @var EloquentCollection<int, PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem> $items */
            $items = $document->items()->get();

            $document->taxDocumentLines()->delete();

            $lines = new EloquentCollection;

            foreach ($rules as $rule) {
                foreach ($items as $item) {
                    /** @var PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item */
                    $lines->push($this->persistLine($document, $rule, $item, $taxExchangeRate));
                }
            }

            $headerTax = $lines
                ->where('is_withholding', false)
                ->sum(fn (TaxDocumentLine $line): float => (float) $line->tax_amount);

            $document->forceFill(['tax_amount' => round($headerTax, 2)])->save();

            return $lines;
        });
    }

    private function persistLine(
        PurchaseOrder|SupplierBill|CustomerInvoice|CreditNote $document,
        TaxRule $rule,
        PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item,
        float|int|string $taxExchangeRate,
    ): TaxDocumentLine {
        $calc = $this->taxCalculator->calculate($rule, $this->commercialBase($item), $taxExchangeRate);

        /** @var TaxDocumentLine $line */
        $line = $document->taxDocumentLines()->make([
            'branch_id' => $document->branch_id,
            'company_id' => $rule->company_id,
            'taxable_item_type' => $item->getMorphClass(),
            'taxable_item_id' => $item->getKey(),
            'tax_rule_id' => $rule->id,
            'account_id' => $rule->account_id,
            'tax_type' => $rule->tax_type,
            'is_withholding' => $rule->is_withholding,
            'is_creditable' => $rule->is_creditable,
            'transaction_currency' => $document->getAttribute('currency') ?? 'IDR',
            ...$calc,
        ]);
        $line->save();

        return $line;
    }

    /**
     * Nilai komersial bersih per item sebelum pajak: qty x harga x (1 - diskon%).
     * line_total v1.4.0 sudah memuat pajak sehingga tidak dipakai sebagai basis di sini.
     */
    private function commercialBase(PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item): float
    {
        $discount = (float) ($item->discount_percent ?? 0);

        return round(
            (float) $item->quantity * (float) $item->unit_price * (1 - ($discount / 100)),
            2,
        );
    }

    private function documentDate(PurchaseOrder|SupplierBill|CustomerInvoice|CreditNote $document): string
    {
        return match (true) {
            $document instanceof PurchaseOrder => $document->order_date->toDateString(),
            $document instanceof SupplierBill => $document->bill_date->toDateString(),
            $document instanceof CustomerInvoice => $document->invoice_date->toDateString(),
            $document instanceof CreditNote => $document->credit_note_date->toDateString(),
        };
    }
}
