<?php

namespace App\Actions\Hr;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollJournalLines;
use Illuminate\Support\Facades\DB;

/**
 * Membukukan pembayaran gaji bersih (T3A-PR5b, #1061): `DR 21210 Payroll Payable / CR Bank`
 * sebesar `total_net_pay`, pada cabang run, tanpa departemen. Pembayaran PPh 21 dan BPJS (21220..21240)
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

            if ($locked->status !== PayrollRun::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $payable = $this->resolver->resolveSettingAccount(
                PayrollJournalLines::PAYABLE,
                $paymentDate,
                PostPayrollJournalAction::GL_ERROR_CODE,
            );

            $amount = (string) $locked->total_net_pay;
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
                        'account_id' => $bankAccountId,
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
                'payment_bank_account_id' => $bankAccountId,
                'paid_at' => now(),
                'paid_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }
}
