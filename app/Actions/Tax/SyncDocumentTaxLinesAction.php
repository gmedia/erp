<?php

namespace App\Actions\Tax;

use App\Actions\Concerns\RoundsLineAmounts;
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
use InvalidArgumentException;

/**
 * Menyinkronkan rincian pajak (tax_document_lines) suatu dokumen dari aturan pajak aktif.
 *
 * Replace atomik dalam satu transaksi: baris lama dihapus lalu dibuat ulang. Dalam transaksi
 * yang sama, header `tax_amount` diset ke jumlah PPN non-withholding, `grand_total` ke
 * (nilai komersial bersih + PPN), dan `amount_due` (Invoice/Bill) ikut disinkronkan agar
 * subledger AR/AP selalu sama dengan GL. Dokumen tanpa baris pajak tetap memakai nilai v1.4.0.
 */
class SyncDocumentTaxLinesAction
{
    use RoundsLineAmounts;

    private const SALES_TAX_TYPE = 'ppn_output';

    private const PURCHASE_TAX_TYPE = 'ppn_input';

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
            $rules = $this->applicableRules($document, $taxGroupId, $date);
            /** @var EloquentCollection<int, PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem> $items */
            $items = $document->items()->get();

            $document->taxDocumentLines()->delete();

            $lines = new EloquentCollection;
            $netCommercialTotal = 0.0;

            $vatRules = $rules->filter(fn (TaxRule $rule): bool => ! $rule->is_withholding)->values();
            $withholdingRules = $rules->filter(fn (TaxRule $rule): bool => $rule->is_withholding)->values();

            foreach ($items as $item) {
                /** @var PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item */
                // Item bebas pajak (tax_percent 0, mis. non-BKP/non-JKP) tidak membentuk baris pajak.
                // Ia tetap masuk grand_total lewat line_total, dan jurnal memakai nilai yang sama.
                if ((float) ($item->tax_percent ?? 0) <= 0) {
                    $netCommercialTotal += $this->roundLineAmount((string) $item->line_total);

                    continue;
                }

                $commercialInput = $this->commercialBase($item);

                // Fase 1: PPN (non-withholding). Pada mode inklusif, base hasil kalkulasi adalah
                // nilai komersial bersih (pra-PPN); itulah basis untuk PPh pada fase 2.
                $netCommercialBase = $commercialInput;

                foreach ($this->vatRulesForItem($item, $vatRules) as $rule) {
                    $line = $this->persistLine($document, $rule, $item, $commercialInput, $taxExchangeRate);
                    $lines->push($line);

                    if ($rule->is_inclusive) {
                        $netCommercialBase = (float) $line->base_amount;
                    }
                }

                // Fase 2: PPh (withholding) selalu dihitung dari base pra-PPN, bukan gross inklusif.
                foreach ($withholdingRules as $rule) {
                    $lines->push($this->persistLine($document, $rule, $item, $netCommercialBase, $taxExchangeRate));
                }

                $netCommercialTotal += $netCommercialBase;
            }

            $headerTax = $lines
                ->where('is_withholding', false)
                ->sum(fn (TaxDocumentLine $line): float => (float) $line->tax_amount);

            $headerTax = round($headerTax, 2);
            $grandTotal = round($netCommercialTotal + $headerTax, 2);

            $document->forceFill([
                'tax_amount' => $headerTax,
                'grand_total' => $grandTotal,
            ]);

            if ($document instanceof CustomerInvoice) {
                $document->forceFill([
                    'amount_due' => $document->balanceBeforeWithholding(),
                ]);
            }

            if ($document instanceof SupplierBill) {
                $document->forceFill([
                    'amount_due' => round($grandTotal - (float) $document->amount_paid, 2),
                ]);
            }

            $document->save();

            return $lines;
        });
    }

    /**
     * Aturan aktif grup pajak yang berlaku untuk dokumen ini. Satu grup bisa memuat PPN keluaran dan masukan
     * sekaligus (mis. PPN-STD bawaan), jadi dokumen penjualan tidak memakai `ppn_input` (selaras dengan
     * `ConfirmSalesOrderAction::salesVatRules()`) dan dokumen pembelian tidak memakai `ppn_output`. Aturan PPh
     * (withholding) tetap ikut.
     *
     * @return EloquentCollection<int, TaxRule>
     */
    private function applicableRules(
        PurchaseOrder|SupplierBill|CustomerInvoice|CreditNote $document,
        int $taxGroupId,
        string $date,
    ): EloquentCollection {
        $excludedTaxType = $document instanceof CustomerInvoice || $document instanceof CreditNote
            ? self::PURCHASE_TAX_TYPE
            : self::SALES_TAX_TYPE;

        return $this->taxRuleLookup->activeRulesFor($taxGroupId, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->tax_type === $excludedTaxType);
    }

    /**
     * Baris dengan `tax_rule_id` eksplisit hanya memakai aturan tersebut, bukan semua aturan PPN grup.
     *
     * @param  EloquentCollection<int, TaxRule>  $vatRules
     * @return EloquentCollection<int, TaxRule>
     */
    private function vatRulesForItem(
        PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item,
        EloquentCollection $vatRules,
    ): EloquentCollection {
        $taxRuleId = $item->getAttribute('tax_rule_id');

        if ($taxRuleId === null) {
            return $vatRules;
        }

        return $vatRules->where('id', (int) $taxRuleId)->values();
    }

    private function persistLine(
        PurchaseOrder|SupplierBill|CustomerInvoice|CreditNote $document,
        TaxRule $rule,
        PurchaseOrderItem|SupplierBillItem|CustomerInvoiceItem|CreditNoteItem $item,
        float $amount,
        float|int|string $taxExchangeRate,
    ): TaxDocumentLine {
        $calc = $this->taxCalculator->calculate($rule, $amount, $taxExchangeRate);

        // PurchaseOrder tidak punya kolom branch_id: cabang diresolusi lewat warehouse
        // (sesuai BranchResolverRegistry). Dokumen lain memakai kolom branch_id langsung.
        $branch = $document instanceof PurchaseOrder
            ? $document->warehouse->branch
            : $document->branch;
        $branchId = $document instanceof PurchaseOrder
            ? $document->warehouse->branch_id
            : $document->branch_id;

        if ($branchId === null) {
            throw new InvalidArgumentException('Document must have a resolvable branch_id for tax lines.');
        }

        /** @var TaxDocumentLine $line */
        $line = $document->taxDocumentLines()->make([
            'branch_id' => $branchId,
            'company_id' => $branch->company_id ?? $rule->company_id ?? 1,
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
