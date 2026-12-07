<?php

namespace App\Actions\Hr;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * Membalik payroll run `posted`/`paid` (T3A-PR5b, #1061) secara atomik. Pada status `paid`,
 * jurnal pembayaran dibalik lebih dulu, lalu jurnal beban/liabilitas. Kunci absensi dan lembur dibuka.
 * Pembalikan memakai ReverseDocumentJournalAction (baris asli dibalik, akun kelompok diterima,
 * periode tertutup ditolak 422).
 */
class ReversePayrollRunAction
{
    public function __construct(
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly PayrollRunSourceLocks $locks,
    ) {}

    public function execute(PayrollRun $run, string $reversalDate, string $reason, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $reversalDate, $reason, $userId): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if (! in_array($locked->status, [PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID], true)) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $reference = $locked->document_number;
            $attributes = [];

            if ($locked->status === PayrollRun::STATUS_PAID) {
                $attributes['payment_reversal_journal_entry_id'] = $this->reverseJournal->execute(
                    $locked,
                    $reference,
                    'pembayaran payroll',
                    $reversalDate,
                    'system',
                    (int) $locked->payment_journal_entry_id,
                )?->id;
            }

            $attributes['reversal_journal_entry_id'] = $this->reverseJournal->execute(
                $locked,
                $reference,
                'payroll',
                $reversalDate,
                'system',
                (int) $locked->journal_entry_id,
            )?->id;

            $this->locks->unlock($locked);

            $locked->update($attributes + [
                'status' => PayrollRun::STATUS_REVERSED,
                'reversed_at' => now(),
                'reversed_by' => $userId,
                'reversal_reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }
}
