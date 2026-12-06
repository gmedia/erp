<?php

namespace App\Actions\Tax;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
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

    public function __construct(
        private readonly ResolveExchangeRateAction $resolveExchangeRate,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi oleh FormRequest.
     */
    public function execute(array $payload): TaxInvoice
    {
        $source = $this->resolveSource($payload);
        $direction = $source instanceof CustomerInvoice ? TaxInvoice::DIRECTION_OUTPUT : TaxInvoice::DIRECTION_INPUT;
        $taxDate = Carbon::parse($payload['tax_date']);
        $branchId = (int) $source->branch_id;
        $currency = strtoupper(trim((string) ($source->currency ?: Currency::BASE_IDR)));
        $taxExchangeRate = $this->resolveTaxExchangeRate($payload, $currency, $taxDate, $branchId);
        $party = $source instanceof CustomerInvoice ? $source->customer : $source->supplier;
        $snapshot = $this->counterpartySnapshot($party);
        $defaults = $this->defaultAmounts($source, $direction, $branchId);

        return DB::transaction(function () use ($payload, $source, $direction, $taxDate, $taxExchangeRate, $branchId, $snapshot, $defaults): TaxInvoice {
            $this->assertTaxDateOpen($taxDate);
            $this->assertPeriodOpenFor($payload, $taxDate);

            return TaxInvoice::query()->create([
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
                'currency' => $source->currency ?: 'IDR',
                'tax_exchange_rate' => $taxExchangeRate,
                'dpp_idr' => $payload['dpp_idr'] ?? $this->toIdr($defaults['dpp'], $taxExchangeRate),
                'ppn_idr' => $payload['ppn_idr'] ?? $this->toIdr($defaults['ppn'], $taxExchangeRate),
                'ppnbm_idr' => $payload['ppnbm_idr'] ?? $this->toIdr($defaults['ppnbm'], $taxExchangeRate),
                'status' => TaxInvoice::STATUS_DRAFT,
                'created_by' => $payload['created_by'] ?? null,
            ]);
        });
    }

    /**
     * Kurs Pajak KMK: nilai eksplisit dipakai apa adanya (tervalidasi). Bila tidak ada dan mata uang
     * asing, diambil dari kurs `tax_kmk` pada tanggal faktur. Tidak pernah fallback ke PSAK 10.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveTaxExchangeRate(array $payload, string $currency, Carbon $taxDate, int $branchId): string
    {
        $explicit = $payload['tax_exchange_rate'] ?? null;

        if ($explicit !== null && trim((string) $explicit) !== '') {
            return $this->plainPositiveRate((string) $explicit);
        }

        if ($currency === Currency::BASE_IDR) {
            return '1.000000';
        }

        return $this->resolveExchangeRate->execute(
            $currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $taxDate,
            $branchId,
            $this->fxCompanyIdForBranch($branchId),
        );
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
     * DPP & PPN default dari baris VAT non-withholding (ppn_output / ppn_input sesuai arah),
     * PPnBM dari baris tax_type = ppnbm. Baris PPh withholding tidak pernah ikut dihitung.
     * DPP dihitung sekali dari baris VAT (tidak digandakan dengan baris PPnBM).
     *
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    private function defaultAmounts(CustomerInvoice|SupplierBill $source, string $direction, int $branchId): array
    {
        $vatTaxType = $direction === TaxInvoice::DIRECTION_OUTPUT ? 'ppn_output' : 'ppn_input';

        $vatLines = $this->nonWithholdingLines($source, $branchId, $vatTaxType);
        $ppnbmLines = $this->nonWithholdingLines($source, $branchId, 'ppnbm');

        return [
            'dpp' => $this->sumDecimal($vatLines, 'dpp_amount'),
            'ppn' => $this->sumDecimal($vatLines, 'tax_amount'),
            'ppnbm' => $this->sumDecimal($ppnbmLines, 'tax_amount'),
        ];
    }

    /**
     * @return EloquentCollection<int, TaxDocumentLine>
     */
    private function nonWithholdingLines(CustomerInvoice|SupplierBill $source, int $branchId, string $taxType): EloquentCollection
    {
        /** @var MorphMany<TaxDocumentLine, CustomerInvoice|SupplierBill> $relation */
        $relation = $source->taxDocumentLines();

        return $relation
            ->where('is_withholding', false)
            ->where('branch_id', $branchId)
            ->where('tax_type', $taxType)
            ->get();
    }

    /**
     * Penjumlahan string bcmath agar tidak ada pembulatan float pada nilai pajak.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $lines
     */
    private function sumDecimal(EloquentCollection $lines, string $column): string
    {
        return $lines->reduce(
            fn (string $carry, TaxDocumentLine $line): string => bcadd($carry, $this->plainDecimal((string) $line->{$column}), 8),
            '0',
        );
    }
}
