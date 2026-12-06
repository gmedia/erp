<?php

namespace App\Actions\Tax;

use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\CreditNote;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membuat Nota Retur (document_kind = nota_retur) yang tertaut ke CreditNote dan Faktur Pajak asal.
 *
 * Total DPP & PPN seluruh Nota Retur aktif pada satu Faktur Pajak asal tidak boleh melebihi
 * DPP & PPN faktur tersebut. Baris asal tidak diubah.
 */
class CreateNotaReturAction
{
    use InteractsWithTaxInvoicePeriod;

    /**
     * @param  array<string, mixed>  $payload  Berisi tax_date, dpp_idr, ppn_idr, ppnbm_idr, tax_invoice_number.
     */
    public function execute(TaxInvoice $original, CreditNote $creditNote, array $payload): TaxInvoice
    {
        $taxDate = Carbon::parse($payload['tax_date']);
        $taxExchangeRate = (string) ($payload['tax_exchange_rate'] ?? $original->tax_exchange_rate);

        return DB::transaction(function () use ($original, $creditNote, $payload, $taxDate, $taxExchangeRate): TaxInvoice {
            $locked = TaxInvoice::query()->whereKey($original->getKey())->lockForUpdate()->firstOrFail();

            $this->assertOriginalReplaceable($locked);
            $this->assertSameBranch($locked, $creditNote);
            $this->assertTaxDateOpen($taxDate);
            $this->assertWithinOriginalTotals($locked, (float) $payload['dpp_idr'], (float) $payload['ppn_idr']);

            return TaxInvoice::query()->create([
                'branch_id' => $locked->branch_id,
                'company_id' => $locked->company_id,
                'direction' => $locked->direction,
                'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
                'source_type' => CreditNote::class,
                'source_id' => $creditNote->getKey(),
                'replaced_tax_invoice_id' => $locked->getKey(),
                'tax_invoice_number' => (string) $payload['tax_invoice_number'],
                'transaction_code' => $payload['transaction_code'] ?? $locked->transaction_code,
                'replacement_sequence' => 0,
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

    private function assertSameBranch(TaxInvoice $original, CreditNote $creditNote): void
    {
        if ((int) $creditNote->branch_id !== (int) $original->branch_id) {
            throw ValidationException::withMessages([
                'credit_note_id' => __('tax_invoices.credit_note_branch_mismatch'),
            ]);
        }
    }

    /**
     * Kumulatif Nota Retur aktif (bukan cancelled) + nilai baru tidak boleh melebihi faktur asal.
     */
    private function assertWithinOriginalTotals(TaxInvoice $original, float $dpp, float $ppn): void
    {
        $activeReturns = TaxInvoice::query()
            ->where('replaced_tax_invoice_id', $original->getKey())
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)
            ->where('status', '!=', TaxInvoice::STATUS_CANCELLED);

        $dppTotal = round((float) (clone $activeReturns)->sum('dpp_idr') + $dpp, 2);
        $ppnTotal = round((float) (clone $activeReturns)->sum('ppn_idr') + $ppn, 2);

        if ($dppTotal > (float) $original->dpp_idr || $ppnTotal > (float) $original->ppn_idr) {
            throw ValidationException::withMessages([
                'dpp_idr' => __('tax_invoices.nota_retur_exceeds_original'),
            ]);
        }
    }
}
