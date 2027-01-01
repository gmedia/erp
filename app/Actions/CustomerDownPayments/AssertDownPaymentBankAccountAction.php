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
    public function execute(int $bankAccountId, string $dpDate): Account
    {
        $primary = Account::query()
            ->with('coaVersion:id,status')
            ->find($bankAccountId);

        if ($primary === null || ! $primary->is_active || $primary->coaVersion->status !== 'active') {
            throw $this->invalidAccount($dpDate);
        }

        $account = $this->accounts->resolveLeafCounterpart($primary, $dpDate);

        if ($account === null || $account->type !== 'asset' || ! $account->is_cash_flow) {
            throw $this->invalidAccount($dpDate);
        }

        return $account;
    }

    private function invalidAccount(string $dpDate): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'customer_down_payment.bank_account_invalid',
            'customer_down_payment.bank_account_invalid',
            ['date' => $dpDate],
        );
    }
}
