<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Konfirmasi/override dan pelepasan match baris statement (T5B-PR9, #1301).
 *
 * Staf keuangan dapat mengonfirmasi usulan mesin (`proposed` → `matched`), mengganti
 * pasangan jurnal, atau melepas match. Validasi kandidat menjaga aturan 1-to-1:
 * baris jurnal harus posted, satu akun dengan rekening rekonsiliasi, dalam perusahaan
 * yang sama, dan belum dipakai baris statement lain.
 */
class ManageBankStatementLineMatchAction
{
    public function __construct(private readonly ReconciliationCompanyResolver $companyResolver) {}

    /**
     * @param  int|null  $branchId  cabang pengguna yang terikat satu cabang; null = semua cabang perusahaan
     */
    public function confirm(
        BankReconciliation $bankReconciliation,
        BankStatementLine $line,
        ?int $journalEntryLineId,
        ?int $branchId = null,
    ): BankStatementLine {
        // Baca non-locking (perusahaan + perusahaan default) SEBELUM transaksi. Membaca
        // `companies`/`branches`/`users` setelah transaksi dimulai membuat ReadView InnoDB
        // (REPEATABLE READ) membeku sebelum baris jurnal dikunci, sehingga kandidat bisa basi.
        $companyId = $this->companyResolver->resolve($bankReconciliation);
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

        return DB::transaction(function () use ($bankReconciliation, $line, $journalEntryLineId, $branchId, $companyId, $defaultCompanyId): BankStatementLine {
            // Serialisasi seluruh mutasi match per rekonsiliasi: lock rekonsiliasi lebih dulu,
            // lalu baris statement, lalu baris jurnal target (urutan id) sebelum cek exists().
            $lockedReconciliation = BankReconciliation::query()
                ->whereKey($bankReconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = BankStatementLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            $this->assertBelongsTo($lockedReconciliation, $locked);

            $targetId = $journalEntryLineId ?? $locked->matched_journal_entry_line_id;

            if ($targetId === null) {
                throw ValidationException::withMessages([
                    'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_required'),
                ]);
            }

            $candidate = $this->findCandidate($lockedReconciliation, $companyId, $defaultCompanyId, $targetId);

            if ($candidate === null) {
                throw ValidationException::withMessages([
                    'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_invalid'),
                ]);
            }

            // Usulan tersimpan tidak ada di payload, jadi tidak terlihat oleh guard controller. Isinya bisa baris
            // cabang lain bila auto-match dijalankan pemegang `view_all_branches`.
            if ($branchId !== null && ! JournalEntryLine::query()->whereKey($targetId)->forBranch($branchId)->exists()) {
                throw new NotFoundHttpException;
            }

            // 1-to-1 mutual exclusivity: satu baris jurnal hanya boleh dipakai satu baris statement
            // DAN tidak boleh sudah dipakai item rekonsiliasi pada arah sebaliknya.
            $usedByOtherLine = BankStatementLine::query()
                ->where('matched_journal_entry_line_id', $targetId)
                ->whereKeyNot($locked->id)
                ->exists();

            if ($usedByOtherLine) {
                throw ValidationException::withMessages([
                    'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_taken'),
                ]);
            }

            $usedByReconciliationItem = BankReconciliationItem::query()
                ->where('journal_entry_line_id', $targetId)
                ->exists();

            if ($usedByReconciliationItem) {
                throw ValidationException::withMessages([
                    'journal_entry_line_id' => __('bank_reconciliation.journal_line_match_taken'),
                ]);
            }

            $locked->update([
                'match_status' => BankStatementLine::MATCH_STATUS_MATCHED,
                'matched_journal_entry_line_id' => $targetId,
            ]);

            return $locked->refresh();
        });
    }

    public function unmatch(BankReconciliation $bankReconciliation, BankStatementLine $line): BankStatementLine
    {
        return DB::transaction(function () use ($bankReconciliation, $line): BankStatementLine {
            // Lock yang sama dengan confirm() agar pelepasan match tidak berlomba dengan match lain.
            $lockedReconciliation = BankReconciliation::query()
                ->whereKey($bankReconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = BankStatementLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            $this->assertBelongsTo($lockedReconciliation, $locked);

            $locked->update([
                'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
                'matched_journal_entry_line_id' => null,
            ]);

            return $locked->refresh();
        });
    }

    private function assertBelongsTo(BankReconciliation $bankReconciliation, BankStatementLine $line): void
    {
        if (in_array($bankReconciliation->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => __('bank_reconciliation.already_final', ['status' => $bankReconciliation->status]),
            ]);
        }

        if ($line->bank_reconciliation_id !== $bankReconciliation->id) {
            throw ValidationException::withMessages([
                'line' => __('bank_reconciliation.statement_line_not_found'),
            ]);
        }
    }

    private function findCandidate(
        BankReconciliation $bankReconciliation,
        ?int $companyId,
        ?int $defaultCompanyId,
        int $journalEntryLineId,
    ): ?JournalEntryLine {
        return JournalEntryLine::query()
            ->whereKey($journalEntryLineId)
            ->where('account_id', $bankReconciliation->account_id)
            ->whereHas('journalEntry', function ($query) use ($companyId, $defaultCompanyId): void {
                $query->where('status', 'posted')
                    ->where(function ($companyQuery) use ($companyId, $defaultCompanyId): void {
                        if ($companyId === null) {
                            $companyQuery->whereNull('company_id');

                            return;
                        }

                        // Baris legacy tanpa company_id hanya boleh dipakai perusahaan default.
                        $companyQuery->where('company_id', $companyId);

                        if ($companyId === $defaultCompanyId) {
                            $companyQuery->orWhereNull('company_id');
                        }
                    });
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }
}
