<?php

namespace App\Services\Hr;

use App\Models\Account;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Support\Accounting\DepartmentPostingRule;

/**
 * Menyusun baris jurnal GL payroll run (T3A-PR5b, #1061). Seluruhnya BCMath, tanpa `(float)`.
 *
 * Setiap item menyumbang nominal bertanda (debit positif, kredit negatif) per kunci
 * (akun, cabang, departemen). Baris dengan kunci sama diagregasi, lalu nilai positif menjadi debit dan
 * negatif menjadi kredit. Karena `gross_income (sudah termasuk gross_up) = net + PPh 21 + BPJS karyawan + potongan lain`,
 * jumlah debit dan kredit selalu sama persis, termasuk saat PPh 21 negatif (lebih bayar Desember).
 *
 * - Beban (52100..52130): cabang dan departemen karyawan; departemen hanya melekat lewat DepartmentPostingRule.
 * - Liabilitas (21210..21240): cabang run, tanpa departemen. Bila karyawan berada di cabang lain,
 *   CreateJournalEntryAction membukukan clearing antar-cabang (1999-IBC) secara otomatis.
 * - Potongan lain (`other_deductions`) tetap ditahan sebagai utang pada 21210 (Payroll Payable).
 */
final class PayrollJournalLines
{
    public const SALARY = 'payroll_salary_expense_account_id';

    public const ALLOWANCE = 'payroll_allowance_expense_account_id';

    public const BPJS_EMPLOYER = 'payroll_bpjs_employer_expense_account_id';

    public const THR = 'payroll_thr_expense_account_id';

    public const PAYABLE = 'payroll_payable_account_id';

    public const PPH21 = 'payroll_pph21_payable_account_id';

    public const BPJS_KESEHATAN = 'payroll_bpjs_kesehatan_payable_account_id';

    public const BPJS_KETENAGAKERJAAN = 'payroll_bpjs_ketenagakerjaan_payable_account_id';

    /** @var list<string> */
    public const SETTING_KEYS = [
        self::SALARY,
        self::ALLOWANCE,
        self::BPJS_EMPLOYER,
        self::THR,
        self::PAYABLE,
        self::PPH21,
        self::BPJS_KESEHATAN,
        self::BPJS_KETENAGAKERJAAN,
    ];

    /**
     * @param  array<string, Account>  $accounts  setting key => akun hasil resolusi
     * @return list<array<string, mixed>>
     */
    public static function build(PayrollRun $run, array $accounts): array
    {
        /** @var array<string, array{account_id: int, branch_id: int, department_id: int|null, amount: string}> $buckets */
        $buckets = [];
        $runBranchId = (int) $run->branch_id;

        $add = static function (string $key, int $branchId, ?int $departmentId, string $amount) use (&$buckets, $accounts): void {
            $account = $accounts[$key];
            $department = DepartmentPostingRule::resolve($departmentId, $account->type);
            $bucketKey = $account->id . '|' . $branchId . '|' . ($department ?? '-');

            $buckets[$bucketKey] ??= [
                'account_id' => (int) $account->id,
                'branch_id' => $branchId,
                'department_id' => $department,
                'amount' => '0.00',
            ];
            $buckets[$bucketKey]['amount'] = PayrollAmounts::add($buckets[$bucketKey]['amount'], $amount);
        };

        $run->items()->orderBy('id')->each(function (PayrollItem $item) use ($add, $runBranchId): void {
            $branchId = (int) $item->branch_id;
            $departmentId = $item->department_id !== null ? (int) $item->department_id : null;

            $allowances = PayrollAmounts::add(
                (string) $item->taxable_allowances,
                (string) $item->non_taxable_allowances,
                (string) $item->overtime_amount,
            );
            $grossUp = (string) $item->gross_up_allowance;
            $thr = (string) $item->thr_bonus_amount;
            // `gross_income` sudah memuat `gross_up_allowance` (PR5a). Gaji pokok (sudah dikurangi potongan cuti
            // tanpa gaji) adalah sisa bruto setelah tunjangan, lembur, THR, dan gross-up, sehingga gross-up
            // hanya didebit sekali (52110) dan tidak ikut terhitung ke 52100.
            $salary = PayrollAmounts::sub(
                PayrollAmounts::sub(PayrollAmounts::sub((string) $item->gross_income, $allowances), $thr),
                $grossUp,
            );

            $bpjsKesehatanEmployer = (string) $item->bpjs_jkn_employer;
            $bpjsKetenagakerjaanEmployer = PayrollAmounts::add(
                (string) $item->bpjs_jkk_employer,
                (string) $item->bpjs_jkm_employer,
                (string) $item->bpjs_jht_employer,
                (string) $item->bpjs_jp_employer,
            );
            $bpjsKesehatanEmployee = (string) $item->bpjs_jkn_employee;
            $bpjsKetenagakerjaanEmployee = PayrollAmounts::add((string) $item->bpjs_jht_employee, (string) $item->bpjs_jp_employee);

            $add(self::SALARY, $branchId, $departmentId, $salary);
            $add(self::ALLOWANCE, $branchId, $departmentId, PayrollAmounts::add($allowances, $grossUp));
            $add(self::THR, $branchId, $departmentId, $thr);
            $add(self::BPJS_EMPLOYER, $branchId, $departmentId, PayrollAmounts::add($bpjsKesehatanEmployer, $bpjsKetenagakerjaanEmployer));

            // Kredit (bertanda negatif) pada cabang run, tanpa departemen.
            $add(self::PAYABLE, $runBranchId, null, PayrollAmounts::sub('0', PayrollAmounts::add((string) $item->net_pay, (string) $item->other_deductions)));
            $add(self::PPH21, $runBranchId, null, PayrollAmounts::sub('0', (string) $item->pph21_amount));
            $add(self::BPJS_KESEHATAN, $runBranchId, null, PayrollAmounts::sub('0', PayrollAmounts::add($bpjsKesehatanEmployer, $bpjsKesehatanEmployee)));
            $add(self::BPJS_KETENAGAKERJAAN, $runBranchId, null, PayrollAmounts::sub('0', PayrollAmounts::add($bpjsKetenagakerjaanEmployer, $bpjsKetenagakerjaanEmployee)));
        });

        $memo = $run->document_number;
        $lines = [];

        foreach ($buckets as $bucket) {
            $comparison = bccomp($bucket['amount'], '0', PayrollAmounts::SCALE);

            if ($comparison === 0) {
                continue;
            }

            $lines[] = [
                'account_id' => $bucket['account_id'],
                'branch_id' => $bucket['branch_id'],
                'department_id' => $bucket['department_id'],
                'debit' => $comparison > 0 ? $bucket['amount'] : '0.00',
                'credit' => $comparison < 0 ? PayrollAmounts::sub('0', $bucket['amount']) : '0.00',
                'memo' => $memo,
            ];
        }

        return $lines;
    }
}
