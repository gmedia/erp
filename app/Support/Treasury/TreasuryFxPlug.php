<?php

namespace App\Support\Treasury;

use App\Actions\AccountingPosting\ResolveControlAccountAction;

/**
 * Penutup selisih kurs terealisasi untuk jurnal Treasury (T3B-PR2, #1049, PSAK 10).
 *
 * Dibuat seimbang secara konstruksi: setelah seluruh baris dijumlahkan, selisih (Σdebit − Σkredit)
 * ditutup dengan satu baris ke akun laba kurs (kredit, 71100) bila debit lebih besar, atau akun rugi
 * kurs (debit, 81100) bila kredit lebih besar. Nilai selalu string BCMath; tidak ada float.
 */
final class TreasuryFxPlug
{
    private const SCALE = 2;

    /**
     * @param  list<array<string, mixed>>  $lines  Baris jurnal dengan debit/credit string.
     * @return array<string, mixed>|null Baris penutup, atau null bila sudah seimbang.
     */
    public static function balance(
        array $lines,
        ResolveControlAccountAction $resolver,
        string $entryDate,
        int $branchId,
        string $memo,
    ): ?array {
        $debitTotal = '0.00';
        $creditTotal = '0.00';

        foreach ($lines as $line) {
            $debitTotal = bcadd($debitTotal, (string) $line['debit'], self::SCALE);
            $creditTotal = bcadd($creditTotal, (string) $line['credit'], self::SCALE);
        }

        $difference = bcsub($debitTotal, $creditTotal, self::SCALE);

        if (bccomp($difference, '0.00', self::SCALE) === 0) {
            return null;
        }

        // Selisih positif: debit berlebih -> butuh kredit tambahan = laba kurs.
        $isGain = bccomp($difference, '0.00', self::SCALE) > 0;
        $settingKey = $isGain ? 'fx_realized_gain_account_id' : 'fx_realized_loss_account_id';
        $amount = ltrim($difference, '-');

        return [
            'account_id' => $resolver->resolveFxAccount($settingKey, $entryDate)->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'debit' => $isGain ? '0.00' : $amount,
            'credit' => $isGain ? $amount : '0.00',
            'memo' => $memo,
        ];
    }
}
