<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\CustomerDownPayment;

/**
 * Akun liabilitas uang muka dan PPN keluarannya di COA yang berlaku pada tanggal jurnal. Dipakai bersama oleh jurnal
 * penerimaan (#2096) dan jurnal pemakaian (#2097), supaya keduanya selalu mengenai akun yang sama.
 */
trait ResolvesCustomerDownPaymentAccounts
{
    public const LIABILITY_ACCOUNT_SETTING = 'customer_down_payment_account_id';

    public const LIABILITY_ACCOUNT_CODE = '21320';

    /**
     * Pencarian per kode bisa menemukan akun buatan perusahaan yang kebetulan memakai kode itu, jadi tipenya diperiksa
     * sebelum dipakai.
     */
    private function downPaymentLiabilityAccount(ResolveControlAccountAction $accounts, string $entryDate): Account
    {
        $account = $accounts->resolveSettingAccount(
            self::LIABILITY_ACCOUNT_SETTING,
            self::LIABILITY_ACCOUNT_CODE,
            $accounts->resolveVersion($entryDate)->id,
        );

        if ($account->type !== 'liability') {
            throw ApiErrorException::translated(
                422,
                'accounting.gl_setting_not_configured',
                'accounting.gl_setting_not_configured',
                ['setting' => self::LIABILITY_ACCOUNT_SETTING],
            );
        }

        return $account;
    }

    private function downPaymentVatAccount(
        ResolveControlAccountAction $accounts,
        CustomerDownPayment $downPayment,
        string $entryDate,
    ): Account {
        return $accounts->resolveTaxAccount(
            $downPayment->taxRule?->account_id,
            'tax_ppn_output_default_account_id',
            $entryDate,
        );
    }
}
