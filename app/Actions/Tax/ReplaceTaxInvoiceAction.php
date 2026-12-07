<?php

namespace App\Actions\Tax;

use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menerbitkan Faktur Pengganti (document_kind = faktur_pengganti).
 *
 * Baris asal TIDAK dihapus atau ditimpa: statusnya hanya dikunci menjadi `replaced`
 * (audit 10 tahun UU KUP). Rantai dibentuk lewat replaced_tax_invoice_id dan replacement_sequence.
 */
class ReplaceTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    /**
     * @param  array<string, mixed>  $payload  Nomor seri baru DJP beserta angka DPP/PPN pengganti.
     */
    public function execute(TaxInvoice $original, array $payload): TaxInvoice
    {
        $taxDate = Carbon::parse($payload['tax_date']);
        $taxExchangeRate = (string) ($payload['tax_exchange_rate'] ?? $original->tax_exchange_rate);

        return DB::transaction(function () use ($original, $payload, $taxDate, $taxExchangeRate): TaxInvoice {
            $locked = TaxInvoice::query()->whereKey($original->getKey())->lockForUpdate()->firstOrFail();

            $this->assertOriginalReplaceable($locked);
            $this->assertTaxDateOpen($taxDate, $locked->branch_id, $locked->company_id);

            $locked->forceFill(['status' => TaxInvoice::STATUS_REPLACED])->save();

            $attributes = $this->derivedAttributesFromOriginal($locked, $taxDate, [
                ...$payload,
                'tax_exchange_rate' => $taxExchangeRate,
            ]);

            return TaxInvoice::query()->create([
                ...$attributes,
                'document_kind' => TaxInvoice::KIND_FAKTUR_PENGGANTI,
                'tax_invoice_number' => (string) $payload['tax_invoice_number'],
                'replacement_sequence' => $locked->replacement_sequence + 1,
            ]);
        });
    }
}
