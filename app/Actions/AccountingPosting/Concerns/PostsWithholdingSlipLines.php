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
     * Baris kredit potong berslip dari alokasi AR (hanya withholding > 0 dengan slip).
     *
     * @param  iterable<ArReceiptAllocation>  $allocations
     * @return list<array{account_id: int|null, amount: string}>
     */
    private function withholdingRowsFromReceipt(iterable $allocations): array
    {
        $rows = [];

        foreach ($allocations as $allocation) {
            $slip = $allocation->withholdingTaxSlip;

            if ($slip instanceof WithholdingTaxSlip) {
                $rows[] = ['account_id' => (int) $slip->account_id, 'amount' => (string) $allocation->withholding_amount];
            }
        }

        return $rows;
    }

    /**
     * Baris kredit potong berslip dari alokasi AP (hanya withholding > 0 dengan slip).
     *
     * @param  iterable<ApPaymentAllocation>  $allocations
     * @return list<array{account_id: int|null, amount: string}>
     */
    private function withholdingRowsFromPayment(iterable $allocations): array
    {
        $rows = [];

        foreach ($allocations as $allocation) {
            $slip = $allocation->withholdingTaxSlip;

            if ($slip instanceof WithholdingTaxSlip) {
                $rows[] = ['account_id' => (int) $slip->account_id, 'amount' => (string) $allocation->withholding_amount];
            }
        }

        return $rows;
    }

    /**
     * Jumlah per akun slip (bcmath) lalu diresolusikan ke akun CoA yang berlaku.
     *
     * @param  list<array{account_id: int|null, amount: string}>  $rows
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
            $key = (string) ($row['account_id'] ?? 'default');
            $perAccount[$key] = [
                'account_id' => $row['account_id'],
                'amount' => bcadd($perAccount[$key]['amount'] ?? '0', $row['amount'], 2),
            ];
        }

        $lines = [];
        foreach ($perAccount as $row) {
            $account = $resolver->resolveTaxAccount($row['account_id'], $settingKey, $entryDate);
            $lines[] = ['account_id' => $account->id, 'amount' => (float) $row['amount']];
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
