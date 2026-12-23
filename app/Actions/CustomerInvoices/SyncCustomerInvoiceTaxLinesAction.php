<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\ExchangeRate;
use App\Models\TaxDocumentLine;
use App\Models\TaxRule;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\DocumentFxSnapshotService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Menghitung ulang `tax_document_lines` faktur draf setelah barisnya dibuat ulang (#1993).
 *
 * Baris pajak menunjuk id baris faktur. Bila id itu sudah tidak ada, jurnal memakai `line_total` (termasuk PPN)
 * sebagai pendapatan lalu menambahkan PPN sekali lagi. Faktur tidak menyimpan grup pajaknya, jadi grup diambil dari
 * aturan pada baris pajak yang ada; faktur tanpa baris pajak (mode legacy) tidak disentuh.
 *
 * Tidak membuka transaksi: pemanggil wajib membungkusnya bersama pembuatan ulang baris.
 */
class SyncCustomerInvoiceTaxLinesAction
{
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly SyncDocumentTaxLinesAction $syncDocumentTaxLines,
        private readonly ResolveExchangeRateAction $exchangeRates,
    ) {}

    /**
     * @throws ValidationException 422 bila baris kena pajak tidak lagi punya aturan PPN yang berlaku
     */
    public function execute(CustomerInvoice $invoice): void
    {
        $taxGroupId = $this->taxGroupId($invoice);

        if ($taxGroupId === null) {
            return;
        }

        $taxLines = $this->syncDocumentTaxLines->execute(
            $invoice,
            $taxGroupId,
            $invoice->invoice_date->toDateString(),
            $this->taxExchangeRate($invoice),
        );

        $this->reconcileLineTotals($invoice, $taxLines);
        $this->reconcileHeader($invoice);
    }

    /**
     * Draf yang disunting sebelum #1993 masih membawa baris pajak yatim; perbaiki sebelum dijurnal.
     */
    public function repairOrphans(CustomerInvoice $invoice): void
    {
        $hasOrphans = $invoice->taxDocumentLines()
            ->where('taxable_item_type', (new CustomerInvoiceItem)->getMorphClass())
            ->whereNotIn('taxable_item_id', $invoice->items()->select('id'))
            ->exists();

        if ($hasOrphans) {
            $this->execute($invoice);
        }
    }

    private function taxGroupId(CustomerInvoice $invoice): ?int
    {
        $taxRuleId = $invoice->taxDocumentLines()->orderBy('id')->value('tax_rule_id');

        return $taxRuleId === null
            ? null
            : (int) TaxRule::query()->whereKey($taxRuleId)->value('tax_group_id');
    }

    /**
     * `line_total` = nilai bersih + PPN dari baris pajaknya. Tarif nominal baris bisa berbeda dari pajak sebenarnya
     * (DPP nilai lain, harga termasuk PPN).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    private function reconcileLineTotals(CustomerInvoice $invoice, EloquentCollection $taxLines): void
    {
        $vatLines = $taxLines->where('is_withholding', false)->groupBy('taxable_item_id');

        foreach ($invoice->items()->where('tax_percent', '>', 0)->get() as $item) {
            $itemVatLines = $vatLines->get($item->getKey());

            if ($itemVatLines === null) {
                throw ValidationException::withMessages([
                    'items' => [__('customer_invoices.tax_rule_not_effective', [
                        'date' => $invoice->invoice_date->toDateString(),
                    ])],
                ]);
            }

            $item->update([
                'line_total' => $itemVatLines->reduce(
                    fn (string $total, TaxDocumentLine $line): string => bcadd($total, (string) $line->tax_amount, 2),
                    (string) $itemVatLines->first()->base_amount,
                ),
            ]);
        }
    }

    /**
     * Header seimbang (subtotal - diskon + pajak = grand total), lalu nilai dasar mengikuti total akhir.
     */
    private function reconcileHeader(CustomerInvoice $invoice): void
    {
        $taxAmount = (string) $invoice->tax_amount;
        $grandTotal = (string) $invoice->grand_total;
        $subtotal = bcsub(bcadd($grandTotal, (string) $invoice->discount_amount, 2), $taxAmount, 2);

        $invoice->update([
            'subtotal' => $subtotal,
            ...$this->fxSnapshot($invoice, $subtotal, $taxAmount, $grandTotal),
        ]);
    }

    /**
     * Kurs baris pajak: IDR = 1; valas memakai Kurs Pajak KMK pada tanggal faktur, selain itu kurs komersial faktur.
     * Urutan yang sama dengan GenerateSubscriptionInvoiceAction, satu-satunya penerbit faktur valas kena pajak.
     */
    private function taxExchangeRate(CustomerInvoice $invoice): string
    {
        if (DocumentFxSnapshotService::isBase($invoice->currency)) {
            return '1.000000';
        }

        $taxRate = $this->exchangeRates->resolveRecord(
            $invoice->currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $invoice->invoice_date,
            $invoice->branch_id,
            $invoice->company_id,
        );

        return $taxRate === null
            ? (string) $invoice->exchange_rate
            : DocumentFxCalculator::validatedRateOrFail((string) $taxRate->rate, $invoice->currency, $invoice->invoice_date);
    }
}
