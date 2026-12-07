<?php

namespace App\Actions\Hr;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollJournalLines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Membukukan payroll run `approved` ke GL (T3A-PR5b, #1061).
 *
 * Beban per cabang/departemen karyawan, liabilitas pada cabang run (clearing antar-cabang 1999-IBC
 * dibentuk otomatis oleh CreateJournalEntryAction). Akun diresolusi dari Setting secara fail-closed;
 * penguncian periode dan tahun fiskal ditegakkan oleh CreateJournalEntryAction (422).
 */
class PostPayrollJournalAction
{
    public const GL_ERROR_CODE = 'hr.payroll_gl_account_not_configured';

    public function __construct(
        private readonly ResolveControlAccountAction $resolver,
        private readonly CreateJournalEntryAction $createJournalEntry,
    ) {}

    public function execute(PayrollRun $run, ?string $postingDate, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $postingDate, $userId): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->getKey());

            if ($locked->status !== PayrollRun::STATUS_APPROVED || $locked->journal_entry_id !== null) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $entryDate = $postingDate
                ?? CarbonImmutable::create($locked->period_year, $locked->period_month, 1)->endOfMonth()->toDateString();

            $accounts = [];

            foreach (PayrollJournalLines::SETTING_KEYS as $settingKey) {
                $accounts[$settingKey] = $this->resolver->resolveEntryDateSettingAccount($settingKey, $entryDate, self::GL_ERROR_CODE);
            }

            $lines = PayrollJournalLines::build($locked, $accounts);

            if ($lines === []) {
                throw ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
            }

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $locked->document_number,
                'description' => 'Payroll ' . $locked->document_number,
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PayrollRun::class,
                'source_id' => $locked->id,
                'branch_id' => (int) $locked->branch_id,
                'lines' => $lines,
            ]);

            $locked->update([
                'status' => PayrollRun::STATUS_POSTED,
                'journal_entry_id' => $journal->id,
                'posted_at' => now(),
                'posted_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }
}
