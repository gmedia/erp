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
            $this->assertTaxDateOpen($taxDate);

            $locked->forceFill(['status' => TaxInvoice::STATUS_REPLACED])->save();

            return TaxInvoice::query()->create([
                'branch_id' => $locked->branch_id,
                'company_id' => $locked->company_id,
                'direction' => $locked->direction,
                'document_kind' => TaxInvoice::KIND_FAKTUR_PENGGANTI,
                'source_type' => $locked->source_type,
                'source_id' => $locked->source_id,
                'replaced_tax_invoice_id' => $locked->getKey(),
                'tax_invoice_number' => (string) $payload['tax_invoice_number'],
                'transaction_code' => $payload['transaction_code'] ?? $locked->transaction_code,
                'replacement_sequence' => $locked->replacement_sequence + 1,
                'tax_date' => $taxDate->toDateString(),
                ...$this->taxPeriodFor($taxDate),
                'counterparty_name' => $locked->counterparty_name,
                'counterparty_npwp_16' => $locked->counterparty_npwp_16,
                'counterparty_nik' => $locked->counterparty_nik,
                'counterparty_nitku_22' => $locked->counterparty_nitku_22,
                'counterparty_address' => $locked->counterparty_address,
                'currency' => $locked->currency,
                'tax_exchange_rate' => $taxExchangeRate,
                'dpp_idr' => $payload['dpp_idr'],
                'ppn_idr' => $payload['ppn_idr'],
                'ppnbm_idr' => $payload['ppnbm_idr'] ?? 0,
                'status' => TaxInvoice::STATUS_DRAFT,
                'created_by' => $payload['created_by'] ?? null,
            ]);
        });
    }
}
