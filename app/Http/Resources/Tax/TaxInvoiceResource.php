<?php

namespace App\Http\Resources\Tax;

use App\Models\TaxInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON memuat `id` (FK numerik) dan `ulid` (kunci URL publik). Kurs Pajak KMK dikirim terpisah.
 *
 * @mixin TaxInvoice
 */
class TaxInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'branch_id' => $this->branch_id,
            'company_id' => $this->company_id,
            'direction' => $this->direction,
            'document_kind' => $this->document_kind,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'replaced_tax_invoice_id' => $this->replaced_tax_invoice_id,
            'tax_invoice_number' => $this->tax_invoice_number,
            'transaction_code' => $this->transaction_code,
            'replacement_sequence' => $this->replacement_sequence,
            'tax_date' => $this->tax_date->toDateString(),
            'tax_period_month' => $this->tax_period_month,
            'tax_period_year' => $this->tax_period_year,
            'counterparty_name' => $this->counterparty_name,
            'counterparty_npwp_16' => $this->counterparty_npwp_16,
            'counterparty_nik' => $this->counterparty_nik,
            'counterparty_nitku_22' => $this->counterparty_nitku_22,
            'counterparty_address' => $this->counterparty_address,
            'currency' => $this->currency,
            'tax_exchange_rate' => $this->tax_exchange_rate,
            'dpp_idr' => $this->dpp_idr,
            'ppn_idr' => $this->ppn_idr,
            'ppnbm_idr' => $this->ppnbm_idr,
            'status' => $this->status,
            'coretax_export_batch_id' => $this->coretax_export_batch_id,
            'journal_entry_id' => $this->journal_entry_id,
            'created_by' => $this->created_by,
            'approved_by' => $this->approved_by,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
