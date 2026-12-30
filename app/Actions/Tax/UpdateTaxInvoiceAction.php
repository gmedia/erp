<?php

namespace App\Actions\Tax;

use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Exceptions\ApiErrorException;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ubah Faktur Pajak berstatus draft. Penguncian periode dicek pada tax_date lama DAN baru,
 * agar dokumen tidak bisa dipindahkan keluar/ke dalam periode yang sudah ditutup.
 */
class UpdateTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    /**
     * @param  array<string, mixed>  $payload  Hanya field yang dikirim (partial).
     */
    public function execute(TaxInvoice $taxInvoice, array $payload): TaxInvoice
    {
        return DB::transaction(function () use ($taxInvoice, $payload): TaxInvoice {
            $locked = TaxInvoice::query()->whereKey($taxInvoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TaxInvoice::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => __('tax_invoices.only_draft_editable'),
                ]);
            }

            $this->assertTaxInvoicePeriodOpen($locked);

            $newTaxDate = isset($payload['tax_date']) ? Carbon::parse($payload['tax_date']) : null;

            if ($newTaxDate !== null) {
                $this->assertTaxDateOpen($newTaxDate, $locked->branch_id, $locked->company_id);
            }

            $attributes = $this->editableAttributes($payload, $newTaxDate);
            $locked->fill($attributes);

            // Nilai dan tanggal nota retur pembelian sudah dijurnal dan dihitung dari barang yang diretur.
            if ($locked->isPurchaseNotaRetur()
                && $locked->isDirty(['tax_date', 'tax_exchange_rate', 'dpp_idr', 'ppn_idr', 'ppnbm_idr'])) {
                throw ApiErrorException::translated(422, 'purchase_nota_retur.values_locked', 'purchase_nota_retur.values_locked');
            }

            if ($locked->document_kind === TaxInvoice::KIND_NOTA_RETUR) {
                $this->assertNotaReturEdit($locked);
            }

            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Nota Retur hasil edit tetap wajib DPP > 0 dan tidak boleh melewati batas kumulatif faktur asal.
     */
    private function assertNotaReturEdit(TaxInvoice $locked): void
    {
        if (bccomp((string) $locked->dpp_idr, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'dpp_idr' => __('tax_invoices.nota_retur_dpp_positive'),
            ]);
        }

        // Kunci faktur asal agar edit Nota Retur serentak terhadap faktur yang sama saling menunggu.
        $original = TaxInvoice::query()
            ->whereKey($locked->replaced_tax_invoice_id)
            ->lockForUpdate()
            ->first();

        if ($original === null) {
            return;
        }

        $this->assertNotaReturWithinOriginalCaps(
            $original,
            (string) $locked->dpp_idr,
            (string) $locked->ppn_idr,
            (string) $locked->ppnbm_idr,
            (int) $locked->getKey(),
        );
    }

    /**
     * Hanya kolom dokumen yang boleh diubah; kolom relasi dan status dibuang.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function editableAttributes(array $payload, ?Carbon $newTaxDate): array
    {
        $attributes = array_intersect_key($payload, array_flip([
            'tax_invoice_number',
            'transaction_code',
            'tax_exchange_rate',
            'dpp_idr',
            'ppn_idr',
            'ppnbm_idr',
            'counterparty_npwp_16',
            'counterparty_nik',
            'counterparty_nitku_22',
            'counterparty_address',
        ]));

        if ($newTaxDate !== null) {
            $attributes['tax_date'] = $newTaxDate->toDateString();
            $attributes += $this->taxPeriodFor($newTaxDate, $payload);
        }

        return $attributes;
    }
}
