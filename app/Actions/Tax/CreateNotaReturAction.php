<?php

namespace App\Actions\Tax;

use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membuat Nota Retur (document_kind = nota_retur) yang tertaut ke CreditNote dan Faktur Pajak asal.
 *
 * Hanya untuk faktur keluaran yang sudah diterbitkan (bukan draft). Total DPP, PPN, dan PPnBM
 * seluruh Nota Retur aktif pada satu Faktur Pajak asal tidak boleh melebihi faktur tersebut.
 * Baris asal tidak diubah.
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
            $this->assertOutputDirection($locked);
            $this->assertNotDraft($locked);
            $this->assertCreditNoteMatches($locked, $creditNote);
            $this->assertTaxDateOpen($taxDate, $locked->branch_id, $locked->company_id);
            $this->assertNotaReturWithinOriginalCaps(
                $locked,
                (string) $payload['dpp_idr'],
                (string) $payload['ppn_idr'],
                (string) ($payload['ppnbm_idr'] ?? '0'),
            );

            $attributes = $this->derivedAttributesFromOriginal($locked, $taxDate, [
                ...$payload,
                'tax_exchange_rate' => $taxExchangeRate,
            ]);

            return TaxInvoice::query()->create([
                ...$attributes,
                'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
                'source_type' => CreditNote::class,
                'source_id' => $creditNote->getKey(),
                'tax_invoice_number' => (string) $payload['tax_invoice_number'],
                'replacement_sequence' => 0,
            ]);
        });
    }

    /**
     * CreditNote hanya untuk faktur keluaran; faktur masukan tidak punya nota retur keluar.
     */
    private function assertOutputDirection(TaxInvoice $original): void
    {
        if ($original->direction !== TaxInvoice::DIRECTION_OUTPUT) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.nota_retur_output_only'),
            ]);
        }
    }

    /**
     * Draft belum diterbitkan sehingga tidak boleh menjadi dasar Nota Retur.
     */
    private function assertNotDraft(TaxInvoice $original): void
    {
        if ($original->status === TaxInvoice::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.nota_retur_requires_issued'),
            ]);
        }
    }

    /**
     * CreditNote harus milik cabang yang sama. Bila tertaut ke CustomerInvoice, pelanggan juga harus sama.
     */
    private function assertCreditNoteMatches(TaxInvoice $original, CreditNote $creditNote): void
    {
        if ((int) $creditNote->branch_id !== (int) $original->branch_id) {
            throw ValidationException::withMessages([
                'credit_note_id' => __('tax_invoices.credit_note_branch_mismatch'),
            ]);
        }

        if ($creditNote->customer_invoice_id !== null
            && (int) $creditNote->customer_invoice_id !== (int) $original->source_id) {
            throw ValidationException::withMessages([
                'credit_note_id' => __('tax_invoices.credit_note_source_mismatch'),
            ]);
        }

        if ($original->source_type === CustomerInvoice::class) {
            $sourceInvoice = CustomerInvoice::query()->find($original->source_id);

            if ($sourceInvoice !== null && (int) $creditNote->customer_id !== (int) $sourceInvoice->customer_id) {
                throw ValidationException::withMessages([
                    'credit_note_id' => __('tax_invoices.credit_note_customer_mismatch'),
                ]);
            }
        }
    }
}
