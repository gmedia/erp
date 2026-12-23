<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AutoMatchBankReconciliationAction
{
    /**
     * @param  int|null  $branchId  cabang pengguna yang terikat satu cabang; null = semua cabang perusahaan
     * @return array{matched: int, unmatched: int}
     */
    public function execute(BankReconciliation $bankReconciliation, ?int $branchId = null): array
    {
        // Baca non-locking SEBELUM transaksi: ReadView InnoDB (REPEATABLE READ) beku di awal
        // transaksi, jadi query `companies`/`branches`/`users` setelah lock bisa basi.
        $companyId = app(ReconciliationCompanyResolver::class)->resolve($bankReconciliation);
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

        return DB::transaction(function () use ($bankReconciliation, $companyId, $defaultCompanyId, $branchId): array {
            // Serialisasi semua mutasi match per rekonsiliasi: lock rekonsiliasi lebih dulu,
            // lalu item, lalu baris jurnal kandidat (urutan id) sebelum cek eksklusivitas.
            $bankReconciliation = BankReconciliation::query()
                ->whereKey($bankReconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-check finality SETELAH lock: menutup TOCTOU dengan CompleteBankReconciliationAction
            // yang bisa menyelesaikan rekonsiliasi di antara pre-check controller dan lock ini.
            if (in_array($bankReconciliation->status, ['completed', 'cancelled'], true)) {
                throw ApiErrorException::translated(
                    422,
                    'bank_reconciliation.already_final',
                    'bank_reconciliation.already_final',
                    ['status' => $bankReconciliation->status],
                );
            }

            $unmatchedItems = $bankReconciliation->items()
                ->where('is_reconciled', false)
                ->whereNull('journal_entry_line_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($unmatchedItems->isEmpty()) {
                return ['matched' => 0, 'unmatched' => 0];
            }

            $candidates = $this->loadCandidates($bankReconciliation, $companyId, $defaultCompanyId, $branchId);
            $matched = 0;

            /** @var BankReconciliationItem $item */
            foreach ($unmatchedItems as $item) {
                $matchedLine = $this->findMatch($item, $candidates, $bankReconciliation);

                if ($matchedLine) {
                    $item->update([
                        'journal_entry_line_id' => $matchedLine->id,
                        'is_reconciled' => true,
                    ]);
                    $candidates = $candidates->reject(fn (JournalEntryLine $c): bool => $c->id === $matchedLine->id);
                    $matched++;
                }
            }

            $bankReconciliation->recalculateBalances();

            return [
                'matched' => $matched,
                'unmatched' => $unmatchedItems->count() - $matched,
            ];
        });
    }

    /**
     * @return Collection<int, JournalEntryLine>
     */
    private function loadCandidates(
        BankReconciliation $bankReconciliation,
        ?int $companyId,
        ?int $defaultCompanyId,
        ?int $branchId,
    ): Collection {
        // Kunci SEMUA baris jurnal kandidat lebih dulu (urutan id). Baru SETELAH itu baca
        // pemakaian lintas tabel: membaca BankReconciliationItem/BankStatementLine sebelum
        // lock membuat ReadView InnoDB (REPEATABLE READ) basi terhadap commit konkuren.
        $candidates = JournalEntryLine::query()
            ->where('journal_entry_lines.account_id', $bankReconciliation->account_id)
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->whereHas('journalEntry', function ($query) use ($bankReconciliation, $companyId, $defaultCompanyId): void {
                $query->where('status', 'posted')
                    ->whereBetween('entry_date', [
                        $bankReconciliation->period_start,
                        $bankReconciliation->period_end,
                    ])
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
            ->with(['journalEntry:id,entry_date,reference,description'])
            ->orderBy('journal_entry_lines.id')
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $candidateIds = $candidates->pluck('id')->all();

        // 1-to-1 mutual exclusivity: kandidat tidak boleh sudah dipakai item rekonsiliasi lain
        // maupun baris mutasi bank (arah sebaliknya). Dibaca setelah lock, dibatasi ke kandidat.
        $matchedLineIds = BankReconciliationItem::query()
            ->whereIn('journal_entry_line_id', $candidateIds)
            ->pluck('journal_entry_line_id')
            ->merge(
                BankStatementLine::query()
                    ->whereIn('matched_journal_entry_line_id', $candidateIds)
                    ->pluck('matched_journal_entry_line_id')
            )
            ->unique()
            ->all();

        if ($matchedLineIds === []) {
            return $candidates;
        }

        $taken = array_flip(array_map('intval', $matchedLineIds));

        return $candidates
            ->reject(fn (JournalEntryLine $line): bool => isset($taken[$line->id]))
            ->values();
    }

    private function findMatch(
        BankReconciliationItem $item,
        Collection $candidates,
        BankReconciliation $bankReconciliation,
    ): ?JournalEntryLine {
        // Priority 1: exact reference + amount
        if ($item->reference) {
            $match = $candidates->first(function (JournalEntryLine $line) use ($item): bool {
                return $line->journalEntry->reference === $item->reference
                    && $this->amountMatches($item, $line);
            });

            if ($match) {
                return $match;
            }
        }

        // Priority 2: amount + date within 3 days
        $match = $candidates->first(function (JournalEntryLine $line) use ($item): bool {
            if (! $this->amountMatches($item, $line)) {
                return false;
            }

            $entryDate = $line->journalEntry->entry_date;

            return abs($item->transaction_date->diffInDays($entryDate)) <= 3;
        });

        if ($match) {
            return $match;
        }

        // Priority 3: amount only
        return $candidates->first(fn (JournalEntryLine $line): bool => $this->amountMatches($item, $line));
    }

    private function amountMatches(BankReconciliationItem $item, JournalEntryLine $line): bool
    {
        $itemDebit = (string) $item->debit;
        $itemCredit = (string) $item->credit;
        $lineDebit = (string) $line->debit;
        $lineCredit = (string) $line->credit;

        $hasDebit = bccomp($itemDebit, '0', 2) > 0;
        $hasCredit = bccomp($itemCredit, '0', 2) > 0;

        if ($hasDebit && bccomp($lineDebit, '0', 2) > 0) {
            return bccomp($itemDebit, $lineDebit, 2) === 0;
        }

        if ($hasCredit && bccomp($lineCredit, '0', 2) > 0) {
            return bccomp($itemCredit, $lineCredit, 2) === 0;
        }

        return false;
    }
}
