<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\CustomerDownPayments\Concerns\LocksCustomerDownPayment;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\CustomerDownPayment;
use App\Models\FiscalYear;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Validation\ValidationException;

/**
 * Membuat dan mengubah uang muka draf. Tahun fiskal, nomor, kurs, PPN, dan total selalu ditentukan di sini, tidak pernah
 * oleh klien.
 */
class SaveCustomerDownPaymentAction
{
    use LocksCustomerDownPayment;
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly CalculateCustomerDownPaymentAction $calculate,
        private readonly AssertDownPaymentBankAccountAction $assertBankAccount,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  sudah divalidasi, termasuk `company_id` dan `branch_id`
     */
    public function create(array $attributes): CustomerDownPayment
    {
        return TransactionRetrier::run(function () use ($attributes): CustomerDownPayment {
            $downPayment = new CustomerDownPayment($this->normalized($attributes));
            $this->prepare($downPayment);

            $downPayment->dp_number = $this->numbers->execute(
                documentType: 'customer_down_payment',
                prefix: 'DP',
                branchId: $downPayment->branch_id,
                date: $downPayment->dp_date,
                companyId: $downPayment->company_id,
                existingModel: CustomerDownPayment::class,
                numberColumn: 'dp_number',
            );
            $downPayment->save();

            return $downPayment;
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $attributes  hanya kolom yang dikirim klien
     */
    public function update(CustomerDownPayment $downPayment, array $attributes): CustomerDownPayment
    {
        return TransactionRetrier::run(function () use ($downPayment, $attributes): CustomerDownPayment {
            $locked = $this->lockDraft($downPayment);

            // Dihitung sebelum fill(): setelahnya mata uang lama sudah hilang.
            $currencyChanged = $this->currencyChangesWithoutRate($locked, $attributes);
            $locked->fill($this->normalized($attributes));
            $this->clearRateForCurrencyChange($locked, $attributes, $currencyChanged);
            $this->prepare($locked);
            $locked->save();

            return $locked;
        }, 'concurrency.conflict');
    }

    private function prepare(CustomerDownPayment $downPayment): void
    {
        $dpDate = $downPayment->dp_date->toDateString();

        $downPayment->fiscal_year_id = $this->fiscalYearId($dpDate);
        $downPayment->bank_account_id = $this->assertBankAccount
            ->execute($downPayment->bank_account_id, $dpDate)
            ->id;
        $this->calculate->execute($downPayment);
    }

    /**
     * Nilai uang ditulis sebagai string desimal, dan kurs kosong berarti "tidak dikirim" seperti pada penerimaan AR.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalized(array $attributes): array
    {
        if (isset($attributes['amount'])) {
            $attributes['amount'] = BcMath::round(BcMath::normalizeDecimalString($attributes['amount']) ?? '0', 2);
        }

        if (! isset($attributes['exchange_rate'])) {
            unset($attributes['exchange_rate']);
        }

        return $attributes;
    }

    private function fiscalYearId(string $dpDate): int
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $dpDate)
            ->where('end_date', '>=', $dpDate)
            ->value('id');

        if ($fiscalYearId === null) {
            throw ValidationException::withMessages(['dp_date' => [__('journal_entry.fiscal_year_missing')]]);
        }

        return (int) $fiscalYearId;
    }
}
