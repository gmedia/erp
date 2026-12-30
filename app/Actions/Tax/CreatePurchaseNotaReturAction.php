<?php

namespace App\Actions\Tax;

use App\Actions\AccountingPosting\PostPurchaseNotaReturJournalAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Exceptions\ApiErrorException;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Membuat nota retur pembelian (arah masukan) dari retur pemasok yang sudah dikonfirmasi (#2252).
 *
 * Nota dan jurnal pembalik PPN masukannya dibuat dalam satu transaksi. Baris retur dan faktur asal dikunci lebih
 * dulu, sehingga dua permintaan bersamaan tidak menghasilkan dua nota atau melewati nilai faktur asal.
 */
class CreatePurchaseNotaReturAction
{
    use InteractsWithTaxInvoicePeriod;

    public function __construct(
        private readonly QuotePurchaseNotaReturAction $quote,
        private readonly PostPurchaseNotaReturJournalAction $postJournal,
    ) {}

    /**
     * @param  array{tax_invoice_number: string, tax_date: string, created_by?: int|null}  $payload
     */
    public function execute(SupplierReturn $supplierReturn, TaxInvoice $original, array $payload): TaxInvoice
    {
        $taxDate = Carbon::parse($payload['tax_date']);

        return TransactionRetrier::run(function () use ($supplierReturn, $original, $payload, $taxDate): TaxInvoice {
            $lockedReturn = SupplierReturn::query()->whereKey($supplierReturn->getKey())->lockForUpdate()->firstOrFail();
            $lockedOriginal = TaxInvoice::query()->whereKey($original->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedReturn->activeNotaRetur()->exists()) {
                throw ApiErrorException::translated(422, 'purchase_nota_retur.already_exists', 'purchase_nota_retur.already_exists');
            }

            // Tagihan ikut dikunci supaya tidak bisa dibatalkan di tengah pembuatan nota.
            if ($lockedOriginal->source_type === SupplierBill::class) {
                $lockedOriginal->setRelation('source', SupplierBill::query()->whereKey($lockedOriginal->source_id)->lockForUpdate()->first());
            }

            $quote = $this->quote->execute($lockedOriginal, $lockedReturn);
            $this->assertDateAllowed($taxDate, $lockedReturn, $lockedOriginal);
            $this->assertTaxDateOpen($taxDate, $lockedOriginal->branch_id, $lockedOriginal->company_id);

            $note = TaxInvoice::query()->create([
                ...$this->derivedAttributesFromOriginal($lockedOriginal, $taxDate, [
                    'dpp_idr' => $quote['dpp'],
                    'ppn_idr' => $quote['ppn'],
                    'created_by' => $payload['created_by'] ?? null,
                ]),
                'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
                'source_type' => SupplierReturn::class,
                'source_id' => $lockedReturn->getKey(),
                'tax_invoice_number' => $payload['tax_invoice_number'],
                'replacement_sequence' => 0,
            ]);

            $this->postJournal->execute($note, $lockedReturn, $lockedOriginal, $quote['vat_by_item']);

            return $note->refresh();
        });
    }

    private function assertDateAllowed(Carbon $taxDate, SupplierReturn $supplierReturn, TaxInvoice $original): void
    {
        $message = match (true) {
            $taxDate->lt($original->tax_date) => __('purchase_nota_retur.date_before_original', ['date' => $original->tax_date->format('d/m/Y')]),
            $taxDate->lt($supplierReturn->return_date) => __('purchase_nota_retur.date_before_return', ['date' => $supplierReturn->return_date->format('d/m/Y')]),
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['tax_date' => $message]);
        }
    }
}
