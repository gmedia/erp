<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Faktur Pajak keluaran dengan nomor seri berformat DJP (kode transaksi-tahun.nomor-seri).
 * Angka DPP/PPN di sini hanya data uji; kode produksi tidak menanam tarif statutori.
 *
 * Cabang dokumen dan cabang sumber (CustomerInvoice/SupplierBill) selalu sama, agar
 * guard lintas-cabang tidak tertipu oleh data uji.
 *
 * @extends Factory<TaxInvoice>
 */
class TaxInvoiceFactory extends Factory
{
    protected $model = TaxInvoice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $taxDate = Carbon::today()->subDays(fake()->numberBetween(1, 30));

        return [
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
            'source_type' => CustomerInvoice::class,
            'source_id' => fn (array $attributes): int => $this->sourceIdFor(CustomerInvoice::class, $attributes),
            'replaced_tax_invoice_id' => null,
            'tax_invoice_number' => '010-' . $taxDate->format('y') . '.' . fake()->unique()->numerify('########'),
            'transaction_code' => '010',
            'replacement_sequence' => 0,
            'tax_date' => $taxDate->toDateString(),
            'tax_period_month' => (int) $taxDate->month,
            'tax_period_year' => (int) $taxDate->year,
            'counterparty_name' => fake()->company(),
            'counterparty_npwp_16' => fake()->numerify('################'),
            'counterparty_nik' => null,
            'counterparty_nitku_22' => null,
            'counterparty_address' => fake()->address(),
            'currency' => 'IDR',
            'tax_exchange_rate' => 1,
            'dpp_idr' => fake()->randomFloat(2, 1_000_000, 50_000_000),
            'ppn_idr' => fake()->randomFloat(2, 100_000, 5_000_000),
            'ppnbm_idr' => 0,
            'status' => TaxInvoice::STATUS_DRAFT,
            'coretax_export_batch_id' => null,
            'journal_entry_id' => null,
            'created_by' => null,
            'approved_by' => null,
            'approved_at' => null,
        ];
    }

    /**
     * Faktur masukan: sumber SupplierBill di cabang yang sama.
     */
    public function input(): static
    {
        return $this->state(fn (): array => [
            'direction' => TaxInvoice::DIRECTION_INPUT,
            'source_type' => SupplierBill::class,
            'source_id' => fn (array $attributes): int => $this->sourceIdFor(SupplierBill::class, $attributes),
        ]);
    }

    public function ready(): static
    {
        return $this->state(fn (): array => ['status' => TaxInvoice::STATUS_READY_TO_EXPORT]);
    }

    /**
     * Membuat sumber (CustomerInvoice/SupplierBill) di cabang yang sama dengan dokumen.
     *
     * @param  class-string<CustomerInvoice|SupplierBill>  $sourceClass
     * @param  array<string, mixed>  $attributes
     */
    private function sourceIdFor(string $sourceClass, array $attributes): int
    {
        $factory = $sourceClass === SupplierBill::class ? SupplierBill::factory() : CustomerInvoice::factory();

        return (int) $factory->create(['branch_id' => $attributes['branch_id']])->getKey();
    }
}
