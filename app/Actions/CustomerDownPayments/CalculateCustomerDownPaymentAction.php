<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Currency;
use App\Models\CustomerDownPayment;
use App\Models\ExchangeRate;
use App\Models\TaxRule;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Services\Tax\TaxCalculatorService;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Validation\ValidationException;

/**
 * Mengisi kurs, PPN keluaran, dan total uang muka dari `amount`, mata uang, grup pajak, dan tanggalnya. Tidak menyimpan
 * dan tidak membuka transaksi.
 *
 * `amount` selalu nilai bersih, jadi aturan yang ditandai inklusif tetap dihitung di atasnya.
 */
class CalculateCustomerDownPaymentAction
{
    use SnapshotsDocumentFx;

    /** Batas `journal_entry_lines.debit`/`credit` dan `total_amount`, decimal(15,2). */
    private const MAX_AMOUNT = '9999999999999.99';

    private const OUTPUT_VAT = 'ppn_output';

    public function __construct(
        private readonly DocumentFxCalculator $fx,
        private readonly ResolveExchangeRateAction $exchangeRates,
        private readonly TaxRuleLookupService $taxRules,
        private readonly TaxCalculatorService $taxCalculator,
    ) {}

    /**
     * @throws ApiErrorException 422 bila grup pajak tidak punya aturan PPN keluaran pada tanggal itu, atau kurs tidak ada
     * @throws ValidationException 422 bila nilainya melebihi batas jurnal
     */
    public function execute(CustomerDownPayment $downPayment): void
    {
        $rate = $this->fxPaymentSnapshot($downPayment, $downPayment->amount, 'dp_date')['exchange_rate'];

        $downPayment->fill(['exchange_rate' => $rate, ...$this->taxSnapshot($downPayment, $rate)]);

        $total = bcadd($downPayment->amount, $downPayment->tax_amount, 2);
        // Dijumlahkan dari kedua sisi kredit jurnal, bukan total x kurs, agar sama persis dengan debit bank.
        $baseAmount = bcadd(
            $this->fx->toBaseAmount($downPayment->amount, $rate),
            $this->fx->toBaseAmount($downPayment->tax_amount, $rate),
            2,
        );

        if (bccomp($total, self::MAX_AMOUNT, 2) > 0 || bccomp($baseAmount, self::MAX_AMOUNT, 2) > 0) {
            throw ValidationException::withMessages(['amount' => [__('customer_down_payment.amount_too_large')]]);
        }

        $downPayment->fill(['total_amount' => $total, 'base_amount' => $baseAmount]);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function taxSnapshot(CustomerDownPayment $downPayment, string $commercialRate): array
    {
        if ($downPayment->tax_group_id === null) {
            return [
                'tax_rule_id' => null,
                'rate_percent_snapshot' => null,
                'dpp_multiplier_snapshot' => null,
                'dpp_amount' => null,
                'tax_amount' => '0.00',
                'tax_exchange_rate' => null,
                'tax_amount_idr' => null,
            ];
        }

        $rule = $this->outputVatRule($downPayment->tax_group_id, $downPayment->dp_date->toDateString());
        $taxRate = $this->taxExchangeRate($downPayment, $commercialRate);
        $tax = $this->taxCalculator->calculate($this->withoutInclusive($rule), $downPayment->amount, $taxRate);

        return [
            'tax_rule_id' => $rule->id,
            'rate_percent_snapshot' => $rule->rate_percent,
            'dpp_multiplier_snapshot' => $rule->dpp_multiplier,
            'dpp_amount' => $this->decimal($tax['dpp_amount']),
            'tax_amount' => $this->decimal($tax['tax_amount']),
            'tax_exchange_rate' => $taxRate,
            'tax_amount_idr' => $this->decimal($tax['tax_amount_idr']),
        ];
    }

    private function outputVatRule(int $taxGroupId, string $dpDate): TaxRule
    {
        return $this->taxRules->activeRulesFor($taxGroupId, $dpDate, self::OUTPUT_VAT)
            ->first(fn (TaxRule $rule): bool => ! $rule->is_withholding)
            ?? throw ApiErrorException::translated(
                422,
                'customer_down_payment.tax_rule_not_effective',
                'customer_down_payment.tax_rule_not_effective',
                ['date' => $dpDate],
            );
    }

    /**
     * Salinan aturan dengan rumus eksklusif. Model asli tidak diubah.
     */
    private function withoutInclusive(TaxRule $rule): TaxRule
    {
        if (! $rule->is_inclusive) {
            return $rule;
        }

        $exclusive = clone $rule;
        $exclusive->is_inclusive = false;

        return $exclusive;
    }

    /**
     * Hanya untuk `tax_amount_idr`. Urutannya sama dengan faktur pelanggan: IDR = 1; valas memakai Kurs Pajak KMK pada
     * tanggal dokumen, selain itu kurs komersial dokumen.
     */
    private function taxExchangeRate(CustomerDownPayment $downPayment, string $commercialRate): string
    {
        if (DocumentFxSnapshotService::isBase($downPayment->currency)) {
            return '1.000000';
        }

        $taxRate = $this->exchangeRates->resolveRecord(
            $downPayment->currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $downPayment->dp_date,
            $downPayment->branch_id,
            $downPayment->company_id,
        );

        return $taxRate === null
            ? $commercialRate
            : DocumentFxCalculator::validatedRateOrFail((string) $taxRate->rate, $downPayment->currency, $downPayment->dp_date);
    }

    /**
     * Hasil TaxCalculatorService sudah dibulatkan ke 2 desimal; di sini hanya ditulis sebagai string desimal.
     */
    private function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
