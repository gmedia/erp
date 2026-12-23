<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mesin auto-match statement bank berbasis aturan (T5B-PR9, #1301).
 *
 * - Kandidat: `journal_entry_lines` pada akun bank rekonsiliasi, jurnal posted,
 *   dalam perusahaan yang sama, dan belum dipakai baris statement/rekonsiliasi lain.
 *   Pengguna yang terikat satu cabang hanya memakai baris jurnal cabangnya (#2020).
 * - Pencocokan arah: kredit statement (uang masuk) ↔ debit jurnal; debit statement
 *   (uang keluar) ↔ kredit jurnal.
 * - Semua selisih nominal dan toleransi dihitung dengan BCMath (tanpa float).
 * - Alokasi greedy deterministik: pasangan dengan skor exact tertinggi menang lebih
 *   dulu, lalu toleransi, prioritas aturan, dan id sebagai tie-breaker. Satu baris
 *   jurnal tidak pernah dipakai dua baris statement (1-to-1).
 * - `auto_confirm_exact` + toleransi nominal 0.00 menandai baris `matched`; selain
 *   itu baris menjadi `proposed` agar staf keuangan tetap meninjau.
 */
class AutoMatchBankStatementLinesAction
{
    public function __construct(private readonly ReconciliationCompanyResolver $companyResolver) {}

    /**
     * @param  int|null  $branchId  cabang pengguna yang terikat satu cabang; null = semua cabang perusahaan
     * @return array{matched: int, proposed: int, unmatched: int, rules_applied: int, used_fallback: bool}
     */
    public function execute(BankReconciliation $bankReconciliation, ?int $branchId = null): array
    {
        // Baca non-locking SEBELUM transaksi (perusahaan, perusahaan default, aturan aktif).
        // ReadView InnoDB (REPEATABLE READ) beku di awal transaksi, jadi query ini harus
        // selesai sebelum baris jurnal dikunci agar tidak membaca snapshot yang basi.
        $companyId = $this->companyResolver->resolve($bankReconciliation);
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();
        [$rules, $usedFallback] = $this->loadRules($bankReconciliation, $companyId);

        return DB::transaction(function () use ($bankReconciliation, $companyId, $defaultCompanyId, $branchId, $rules, $usedFallback): array {
            // Lock rekonsiliasi lebih dulu (serialisasi semua mutasi match), lalu baris statement
            // dan baris jurnal kandidat (urutan id) sebelum cek eksklusivitas lintas tabel.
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

            /** @var Collection<int, BankStatementLine> $lines */
            $lines = BankStatementLine::query()
                ->where('bank_reconciliation_id', $bankReconciliation->id)
                ->where('match_status', BankStatementLine::MATCH_STATUS_UNMATCHED)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lines->isEmpty()) {
                return ['matched' => 0, 'proposed' => 0, 'unmatched' => 0, 'rules_applied' => 0, 'used_fallback' => false];
            }

            $candidates = $this->loadCandidates($bankReconciliation, $companyId, $defaultCompanyId, $branchId);

            if ($candidates->isEmpty()) {
                return [
                    'matched' => 0,
                    'proposed' => 0,
                    'unmatched' => $lines->count(),
                    'rules_applied' => $rules->count(),
                    'used_fallback' => $usedFallback,
                ];
            }

            $pairs = $this->buildPairs($lines, $rules, $candidates);
            usort($pairs, $this->comparePairs(...));

            $linesById = $lines->keyBy('id');
            $usedJournalLineIds = [];
            $matchedStatementLineIds = [];
            $matched = 0;
            $proposed = 0;

            foreach ($pairs as $pair) {
                if (
                    isset($usedJournalLineIds[$pair['journal_line_id']])
                    || isset($matchedStatementLineIds[$pair['statement_line_id']])
                ) {
                    continue;
                }

                $line = $linesById->get($pair['statement_line_id']);

                if (! $line instanceof BankStatementLine) {
                    continue;
                }

                $status = $pair['confirm']
                    ? BankStatementLine::MATCH_STATUS_MATCHED
                    : BankStatementLine::MATCH_STATUS_PROPOSED;

                $line->update([
                    'match_status' => $status,
                    'matched_journal_entry_line_id' => $pair['journal_line_id'],
                ]);

                $usedJournalLineIds[$pair['journal_line_id']] = true;
                $matchedStatementLineIds[$pair['statement_line_id']] = true;

                if ($status === BankStatementLine::MATCH_STATUS_MATCHED) {
                    $matched++;
                } else {
                    $proposed++;
                }
            }

            return [
                'matched' => $matched,
                'proposed' => $proposed,
                'unmatched' => $lines->count() - $matched - $proposed,
                'rules_applied' => $rules->count(),
                'used_fallback' => $usedFallback,
            ];
        });
    }

    /**
     * @return array{0: Collection<int, BankReconciliationRule>, 1: bool}
     */
    private function loadRules(BankReconciliation $bankReconciliation, ?int $companyId): array
    {
        $rules = BankReconciliationRule::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->whereNull('bank_account_id')
                ->orWhere('bank_account_id', $bankReconciliation->account_id))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        if ($rules->isNotEmpty()) {
            return [$rules, false];
        }

        return [collect([BankReconciliationRule::fallback()]), true];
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
        $windowStart = $bankReconciliation->period_start
            ->copy()
            ->subDays(BankReconciliationRule::MAX_DATE_TOLERANCE_DAYS);
        $windowEnd = $bankReconciliation->period_end
            ->copy()
            ->addDays(BankReconciliationRule::MAX_DATE_TOLERANCE_DAYS);

        // Kunci SEMUA baris jurnal kandidat lebih dulu (urutan id). Baru SETELAH itu baca
        // pemakaian lintas tabel: membaca BankStatementLine/BankReconciliationItem sebelum
        // lock membuat ReadView InnoDB (REPEATABLE READ) basi terhadap commit konkuren.
        $candidates = JournalEntryLine::query()
            ->where('account_id', $bankReconciliation->account_id)
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->whereHas('journalEntry', function ($query) use ($companyId, $defaultCompanyId, $windowStart, $windowEnd): void {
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
                    })
                    ->whereBetween('entry_date', [$windowStart->toDateString(), $windowEnd->toDateString()]);
            })
            ->with(['journalEntry:id,entry_date,reference,description,company_id'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $candidateIds = $candidates->pluck('id')->all();

        $usedJournalLineIds = BankStatementLine::query()
            ->whereIn('matched_journal_entry_line_id', $candidateIds)
            ->pluck('matched_journal_entry_line_id')
            ->merge(
                BankReconciliationItem::query()
                    ->whereIn('journal_entry_line_id', $candidateIds)
                    ->pluck('journal_entry_line_id')
            )
            ->unique()
            ->all();

        if ($usedJournalLineIds === []) {
            return $candidates;
        }

        $taken = array_flip(array_map('intval', $usedJournalLineIds));

        return $candidates
            ->reject(fn (JournalEntryLine $line): bool => isset($taken[$line->id]))
            ->values();
    }

    /**
     * @param  Collection<int, BankStatementLine>  $lines
     * @param  Collection<int, BankReconciliationRule>  $rules
     * @param  Collection<int, JournalEntryLine>  $candidates
     * @return list<array{
     *     statement_line_id: int,
     *     journal_line_id: int,
     *     statement_date: string,
     *     amount_exact: bool,
     *     reference_matched: bool,
     *     description_matched: bool,
     *     amount_diff: string,
     *     date_diff: int,
     *     rule_priority: int,
     *     confirm: bool
     * }>
     */
    private function buildPairs(Collection $lines, Collection $rules, Collection $candidates): array
    {
        $pairs = [];

        foreach ($lines as $line) {
            $direction = $this->statementDirection($line);

            if ($direction === null) {
                continue;
            }

            foreach ($rules as $rule) {
                $referencePattern = $this->normalizeText($rule->reference_pattern);

                if ($referencePattern !== null && ! $this->matchesLiteral($line->reference_number, $referencePattern)) {
                    continue;
                }

                $descriptionKeyword = $this->normalizeText($rule->description_keyword);

                if ($descriptionKeyword !== null && ! $this->matchesLiteral($line->description, $descriptionKeyword)) {
                    continue;
                }

                $tolerance = $this->decimal($rule->amount_tolerance);

                foreach ($candidates as $candidate) {
                    $journalAmount = $direction['side'] === 'debit'
                        ? $this->decimal($candidate->debit)
                        : $this->decimal($candidate->credit);

                    if (bccomp($journalAmount, '0', 2) <= 0) {
                        continue;
                    }

                    $amountDiff = $this->absDiff($direction['amount'], $journalAmount);

                    if (bccomp($amountDiff, $tolerance, 2) > 0) {
                        continue;
                    }

                    $dateDiff = $this->dateDiff($line->transaction_date, $candidate->journalEntry->entry_date);

                    if ($dateDiff > $rule->date_tolerance_days) {
                        continue;
                    }

                    $pairs[] = [
                        'statement_line_id' => $line->id,
                        'journal_line_id' => $candidate->id,
                        'statement_date' => $line->transaction_date->toDateString(),
                        'amount_exact' => bccomp($amountDiff, '0', 2) === 0,
                        'reference_matched' => $referencePattern !== null,
                        'description_matched' => $descriptionKeyword !== null,
                        'amount_diff' => $amountDiff,
                        'date_diff' => $dateDiff,
                        'rule_priority' => $rule->priority,
                        'confirm' => $this->shouldAutoConfirm($rule),
                    ];
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  array{statement_line_id: int, journal_line_id: int, statement_date: string, amount_exact: bool, reference_matched: bool, description_matched: bool, amount_diff: string, date_diff: int, rule_priority: int, confirm: bool}  $a
     * @param  array{statement_line_id: int, journal_line_id: int, statement_date: string, amount_exact: bool, reference_matched: bool, description_matched: bool, amount_diff: string, date_diff: int, rule_priority: int, confirm: bool}  $b
     */
    private function comparePairs(array $a, array $b): int
    {
        return ($b['amount_exact'] <=> $a['amount_exact'])
            ?: ($b['reference_matched'] <=> $a['reference_matched'])
            ?: ($b['description_matched'] <=> $a['description_matched'])
            ?: bccomp($a['amount_diff'], $b['amount_diff'], 2)
            ?: ($a['date_diff'] <=> $b['date_diff'])
            ?: ($a['rule_priority'] <=> $b['rule_priority'])
            ?: strcmp($a['statement_date'], $b['statement_date'])
            ?: ($a['statement_line_id'] <=> $b['statement_line_id'])
            ?: ($a['journal_line_id'] <=> $b['journal_line_id']);
    }

    private function shouldAutoConfirm(BankReconciliationRule $rule): bool
    {
        return $rule->auto_confirm_exact
            && bccomp($this->decimal($rule->amount_tolerance), '0.00', 2) === 0;
    }

    /**
     * @return array{side: 'debit'|'credit', amount: string}|null
     */
    private function statementDirection(BankStatementLine $line): ?array
    {
        $debit = $this->decimal($line->debit_amount);
        $credit = $this->decimal($line->credit_amount);
        $hasDebit = bccomp($debit, '0', 2) > 0;
        $hasCredit = bccomp($credit, '0', 2) > 0;

        // Uang masuk (kredit statement) menambah saldo bank: cocok dengan debit jurnal.
        if ($hasCredit && ! $hasDebit) {
            return ['side' => 'debit', 'amount' => $credit];
        }

        // Uang keluar (debit statement) mengurangi saldo bank: cocok dengan kredit jurnal.
        if ($hasDebit && ! $hasCredit) {
            return ['side' => 'credit', 'amount' => $debit];
        }

        if ($hasCredit) {
            $net = bcsub($credit, $debit, 2);

            if (bccomp($net, '0', 2) > 0) {
                return ['side' => 'debit', 'amount' => $net];
            }

            if (bccomp($net, '0', 2) < 0) {
                return ['side' => 'credit', 'amount' => bcsub('0', $net, 2)];
            }
        }

        return null;
    }

    /**
     * BCMath tidak menerima string kosong (PHP 8.4 melempar ValueError).
     */
    private function decimal(mixed $value): string
    {
        $decimal = trim((string) $value);

        return $decimal === '' ? '0.00' : $decimal;
    }

    private function absDiff(string $left, string $right): string
    {
        $diff = bcsub($left, $right, 2);

        return bccomp($diff, '0', 2) < 0 ? bcsub('0', $diff, 2) : $diff;
    }

    private function dateDiff(Carbon $left, Carbon $right): int
    {
        return (int) abs($left->copy()->startOfDay()->diffInDays($right->copy()->startOfDay(), false));
    }

    /**
     * Pencocokan literal case-insensitive (substring), bukan regex.
     */
    private function matchesLiteral(?string $haystack, string $needle): bool
    {
        $normalizedHaystack = $this->normalizeText($haystack);

        if ($normalizedHaystack === null) {
            return false;
        }

        return mb_stripos($normalizedHaystack, $needle) !== false;
    }

    private function normalizeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $normalized === '' ? null : mb_strtolower($normalized);
    }
}
