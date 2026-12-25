<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;

/**
 * Akun penerima harus akun kas/bank aktif tanpa anak di COA yang berlaku pada tanggal uang muka. Diperiksa saat disimpan
 * dan sekali lagi saat dikonfirmasi, karena akunnya bisa berubah di antaranya.
 */
class AssertDownPaymentBankAccountAction
{
    public function __construct(
        private readonly ResolveControlAccountAction $accounts,
    ) {}

    /**
     * @throws ApiErrorException 422 bila akun tidak memenuhi syarat
     */
    public function execute(int $bankAccountId, string $dpDate): void
    {
        $isValid = Account::query()
            ->whereKey($bankAccountId)
            ->where('coa_version_id', $this->accounts->resolveVersion($dpDate)->id)
            ->where('is_active', true)
            ->where('type', 'asset')
            ->where('is_cash_flow', true)
            ->whereDoesntHave('children')
            ->exists();

        if (! $isValid) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.bank_account_invalid',
                'customer_down_payment.bank_account_invalid',
                ['date' => $dpDate],
            );
        }
    }
}
