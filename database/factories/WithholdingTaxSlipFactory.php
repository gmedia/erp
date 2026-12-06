<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Bukti Potong PPh dengan nomor seri berformat produksi (BP-PPH23-YYYY-NNNN).
 * Tarif & akun diambil dari relasi TaxRule (bukan konstanta), sehingga tidak ada tarif yang ditanam.
 *
 * @extends Factory<WithholdingTaxSlip>
 */
class WithholdingTaxSlipFactory extends Factory
{
    protected $model = WithholdingTaxSlip::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slipDate = Carbon::today()->subDays(fake()->numberBetween(1, 30));
        $dpp = fake()->randomFloat(2, 1_000_000, 50_000_000);
        // Lazy + satu kali: TaxRule dibuat saat atribut pertama diminta, lalu dipakai ulang.
        $ruleCache = null;
        $rule = function () use (&$ruleCache): TaxRule {
            return $ruleCache ??= TaxRule::factory()->withholding()->create();
        };

        return [
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
            'slip_number' => 'BP-PPH23-' . $slipDate->format('Y') . '-' . fake()->unique()->numerify('####'),
            'slip_date' => $slipDate->toDateString(),
            'tax_period_month' => (int) $slipDate->month,
            'tax_period_year' => (int) $slipDate->year,
            'tax_rule_id' => fn () => $rule()->getKey(),
            'account_id' => fn () => $rule()->account_id,
            'customer_invoice_id' => null,
            'supplier_bill_id' => null,
            'ar_receipt_id' => null,
            'ap_payment_id' => null,
            'counterparty_name' => fake()->company(),
            'counterparty_npwp_16' => fake()->numerify('################'),
            'counterparty_nik' => null,
            'counterparty_nitku_22' => null,
            'dpp_amount' => $dpp,
            'rate_percent_snapshot' => fn () => $rule()->rate_percent,
            'withholding_amount' => fn () => round($dpp * (float) $rule()->rate_percent / 100, 2),
            'currency' => 'IDR',
            'tax_exchange_rate' => '1.000000',
            'withholding_amount_idr' => fn () => round($dpp * (float) $rule()->rate_percent / 100, 2),
            'status' => WithholdingTaxSlip::STATUS_DRAFT,
            'coretax_export_batch_id' => null,
            'created_by' => null,
        ];
    }

    public function issued(): static
    {
        return $this->state(fn (): array => ['status' => WithholdingTaxSlip::STATUS_ISSUED]);
    }

    /**
     * Bukti potong untuk Utang PPh (payable_withheld) atas tagihan pemasok.
     */
    public function payable(): static
    {
        return $this->state(fn (): array => [
            'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
            'slip_number' => 'BP-PPH23-' . Carbon::today()->format('Y') . '-' . fake()->unique()->numerify('####'),
        ]);
    }
}
