<?php

namespace App\Actions\SalesOrders;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Models\Account;
use Illuminate\Validation\ValidationException;

/**
 * Akun pendapatan untuk baris pesanan penjualan yang tidak memilih akun sendiri (#1949).
 *
 * Kodenya disediakan semua preset COA dan sama dengan akun pendapatan POS. Null bila bagan akun yang berlaku
 * tidak memilikinya sebagai akun daun; pemanggil yang memutuskan cara menolaknya.
 */
class ResolveDefaultRevenueAccountAction
{
    public const ACCOUNT_CODE = '41000';

    public function __construct(
        private readonly ResolveControlAccountAction $controlAccounts,
    ) {}

    public function execute(string $date): ?Account
    {
        try {
            $account = $this->controlAccounts->execute(self::ACCOUNT_CODE, $date);
        } catch (ValidationException) {
            return null;
        }

        return $account->children()->exists() ? null : $account;
    }
}
