<?php

namespace App\Actions\Tax;

use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Membuat Faktur Pajak normal (document_kind = faktur_pajak, replacement_sequence = 0).
 *
 * - Keluaran (output) bersumber dari CustomerInvoice; masukan (input) dari SupplierBill.
 * - DPP & PPN default dijumlahkan dari baris pajak non-withholding dalam mata uang transaksi,
 *   lalu dikonversi dengan Kurs Pajak KMK (bukan kurs komersial PSAK 10).
 */
class CreateTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi oleh FormRequest.
     */
    public function execute(array $payload): TaxInvoice
    {
        $source = $this->resolveSource($payload);
        $direction = $source instanceof CustomerInvoice ? TaxInvoice::DIRECTION_OUTPUT : TaxInvoice::DIRECTION_INPUT;
        $taxDate = Carbon::parse($payload['tax_date']);
        $taxExchangeRate = (string) ($payload['tax_exchange_rate'] ?? '1.000000');

        $this->assertTaxDateOpen($taxDate);

        $branchId = (int) $source->branch_id;
        $party = $source instanceof CustomerInvoice ? $source->customer : $source->supplier;
        $snapshot = $this->counterpartySnapshot($party);
        $defaults = $this->defaultAmounts($source);

        return DB::transaction(fn (): TaxInvoice => TaxInvoice::query()->create([
            'branch_id' => $branchId,
            'company_id' => $this->companyIdForBranch($branchId),
            'direction' => $direction,
            'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
            'source_type' => $source->getMorphClass(),
            'source_id' => $source->getKey(),
            'replaced_tax_invoice_id' => null,
            'tax_invoice_number' => (string) $payload['tax_invoice_number'],
            'transaction_code' => $payload['transaction_code'] ?? null,
            'replacement_sequence' => 0,
            'tax_date' => $taxDate->toDateString(),
            ...$this->taxPeriodFor($taxDate, $payload),
            ...$snapshot,
            'counterparty_npwp_16' => $payload['counterparty_npwp_16'] ?? $snapshot['counterparty_npwp_16'],
            'counterparty_nik' => $payload['counterparty_nik'] ?? $snapshot['counterparty_nik'],
            'counterparty_nitku_22' => $payload['counterparty_nitku_22'] ?? $snapshot['counterparty_nitku_22'],
            'counterparty_address' => $payload['counterparty_address'] ?? $snapshot['counterparty_address'],
            'currency' => 'IDR',
            'tax_exchange_rate' => $taxExchangeRate,
            'dpp_idr' => $payload['dpp_idr'] ?? $this->toIdr($defaults['dpp'], $taxExchangeRate),
            'ppn_idr' => $payload['ppn_idr'] ?? $this->toIdr($defaults['ppn'], $taxExchangeRate),
            'ppnbm_idr' => $payload['ppnbm_idr'] ?? 0,
            'status' => TaxInvoice::STATUS_DRAFT,
            'created_by' => $payload['created_by'] ?? null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSource(array $payload): CustomerInvoice|SupplierBill
    {
        $sourceType = (string) $payload['source_type'];
        $sourceId = (int) $payload['source_id'];

        return match ($sourceType) {
            CustomerInvoice::class => CustomerInvoice::query()->with('customer')->findOrFail($sourceId),
            SupplierBill::class => SupplierBill::query()->with('supplier')->findOrFail($sourceId),
            default => throw new InvalidArgumentException('Unsupported tax invoice source: ' . $sourceType),
        };
    }

    /**
     * DPP & PPN default dalam mata uang transaksi: jumlah baris pajak non-withholding dokumen sumber.
     *
     * @return array{dpp: string, ppn: string}
     */
    private function defaultAmounts(CustomerInvoice|SupplierBill $source): array
    {
        $lines = $source->taxDocumentLines()->where('is_withholding', false);

        return [
            'dpp' => (string) $lines->sum('dpp_amount'),
            'ppn' => (string) $lines->sum('tax_amount'),
        ];
    }
}
