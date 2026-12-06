<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceiptAllocation;
use App\Models\WithholdingTaxSlip;

/**
 * Agregasi baris jurnal kredit potong PPh (T1A-PR5) per akun slip.
 *
 * Pemanggil memetakan alokasi berslip menjadi baris bernilai (account_id slip, amount) lebih dulu,
 * sehingga helper ini tidak mengakses properti dinamis model. Daftar kosong -> jurnal tetap
 * identik dengan mode legacy v1.4.0.
 */
trait PostsWithholdingSlipLines
{
    /**
     * Baris kredit potong berslip dari alokasi (AR atau AP). Hanya alokasi ber-slip yang diambil;
     * `account_id` slip wajib (NOT NULL di skema), jadi nilainya langsung dipakai sebagai akun primer.
     *
     * @param  iterable<ArReceiptAllocation|ApPaymentAllocation>  $allocations
     * @return list<array{account_id: int, amount: string}>
     */
    private function withholdingRowsFromAllocations(iterable $allocations): array
    {
        $rows = [];

        foreach ($allocations as $allocation) {
            $slip = $allocation->withholdingTaxSlip;

            if ($slip instanceof WithholdingTaxSlip) {
                $rows[] = [
                    'account_id' => (int) $slip->account_id,
                    'amount' => (string) $allocation->withholding_amount,
                ];
            }
        }

        return $rows;
    }

    /**
     * Jumlah per akun CoA yang sudah diresolusikan (bcmath). Dua slip dengan akun sama digabung
     * setelah resolusi, sehingga fallback null dan akun eksplisit yang sama tidak menjadi baris ganda.
     *
     * @param  list<array{account_id: int, amount: string}>  $rows
     * @return list<array{account_id: int, amount: float}>
     */
    private function withholdingLinesFor(
        array $rows,
        ResolveControlAccountAction $resolver,
        string $entryDate,
        string $settingKey,
    ): array {
        $perAccount = [];

        foreach ($rows as $row) {
            $account = $resolver->resolveTaxAccount($row['account_id'], $settingKey, $entryDate);
            $perAccount[$account->id] = bcadd($perAccount[$account->id] ?? '0', $row['amount'], 2);
        }

        $lines = [];
        foreach ($perAccount as $accountId => $amount) {
            $lines[] = ['account_id' => (int) $accountId, 'amount' => (float) $amount];
        }

        return $lines;
    }

    /**
     * @param  list<array{account_id: int, amount: float}>  $lines
     */
    private function sumWithholding(array $lines): float
    {
        return round(array_sum(array_column($lines, 'amount')), 2);
    }
}
