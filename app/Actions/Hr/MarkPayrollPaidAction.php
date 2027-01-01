<?php

namespace App\Actions\Hr;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollJournalLines;
use Illuminate\Support\Facades\DB;

/**
 * Membukukan pembayaran gaji bersih (T3A-PR5b, #1061): `DR 21210 Payroll Payable / CR Bank`
 * sebesar jumlah `net_pay > 0` (BCMath, identik dengan Bank Transfer CSV), pada cabang run, tanpa departemen.
 * Item `net_pay <= 0` tidak ditransfer sehingga tidak masuk jurnal. Pembayaran PPh 21 dan BPJS (21220..21240)
 * berada di luar langkah ini.
 */
class MarkPayrollPaidAction
{
    public function __construct(
        private readonly ResolveControlAccountAction $resolver,
        private readonly CreateJournalEntryAction $createJournalEntry,
    ) {}

    public function execute(PayrollRun $run, string $paymentDate, int $bankAccountId, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $paymentDate, $bankAccountId, $userId): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if ($locked->status !== PayrollRun::STATUS_POSTED || $locked->payment_journal_entry_id !== null) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $amount = $this->disbursableAmount($locked);

            if (bccomp($amount, '0.00', 2) <= 0) {
                throw ApiErrorException::translated(422, 'hr.payroll_no_payable_amount', 'hr.payroll_no_payable_amount');
            }

            $bankAccount = $this->resolveBankAccount($bankAccountId, $paymentDate);

            $payable = $this->resolver->resolveEntryDateSettingAccount(
                PayrollJournalLines::PAYABLE,
                $paymentDate,
                PostPayrollJournalAction::GL_ERROR_CODE,
            );

            $branchId = (int) $locked->branch_id;

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $paymentDate,
                'reference' => $locked->document_number,
                'description' => 'Pembayaran gaji ' . $locked->document_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PayrollRun::class,
                'source_id' => $locked->id,
                'branch_id' => $branchId,
                'lines' => [
                    [
                        'account_id' => (int) $payable->id,
                        'branch_id' => $branchId,
                        'department_id' => null,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'memo' => $locked->document_number,
                    ],
                    [
                        'account_id' => (int) $bankAccount->id,
                        'branch_id' => $branchId,
                        'department_id' => null,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'memo' => $locked->document_number,
                    ],
                ],
            ]);

            $locked->update([
                'status' => PayrollRun::STATUS_PAID,
                'payment_journal_entry_id' => $journal->id,
                'payment_bank_account_id' => $bankAccount->id,
                'paid_at' => now(),
                'paid_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Jumlah transfer: hanya item `net_pay > 0`, sama dengan Bank Transfer CSV.
     */
    private function disbursableAmount(PayrollRun $run): string
    {
        $total = '0.00';

        foreach ($run->items()->where('net_pay', '>', 0)->pluck('net_pay') as $netPay) {
            $total = bcadd($total, (string) $netPay, 2);
        }

        return $total;
    }

    /**
     * Validasi ulang di dalam transaksi: akun bank aktif, daun, aset, kas/bank, dan dipetakan
     * ke COA yang berlaku pada tanggal pembayaran (akun COA aktif lain dengan kode sama boleh
     * dipakai saat rollover). Mengembalikan akun hasil pemetaan untuk baris jurnal.
     */
    private function resolveBankAccount(int $bankAccountId, string $paymentDate): Account
    {
        $account = Account::query()
            ->with('coaVersion:id,status')
            ->find($bankAccountId);

        if ($account === null || ! $account->is_active || $account->coaVersion->status !== 'active') {
            throw ApiErrorException::translated(422, 'hr.payroll_bank_account_invalid', 'hr.payroll_bank_account_invalid');
        }

        $resolved = $this->resolver->resolveLeafCounterpart($account, $paymentDate);

        if ($resolved === null || $resolved->type !== 'asset' || ! $resolved->is_cash_flow) {
            throw ApiErrorException::translated(422, 'hr.payroll_bank_account_invalid', 'hr.payroll_bank_account_invalid');
        }

        return $resolved;
    }
}
