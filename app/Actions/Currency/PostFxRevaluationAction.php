<?php

namespace App\Actions\Currency;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\FxRevaluation;
use App\Models\FxRevaluationLine;
use App\Services\Currency\FxRevaluationCalculator;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Posting revaluasi draft menjadi jurnal (T2A-PR5, #1031).
 *
 * Akun: AR 11200 & AP 21100 (kontrol), serta akun selisih kurs tak terealisasi dari Setting.
 * Baris jurnal per cabang; selisih lintas cabang ditutup otomatis oleh 1999-IBC
 * (InterBranchClearingService lewat CreateJournalEntryAction). Debit = kredit ditegakkan.
 */
class PostFxRevaluationAction
{
    public const AR_CONTROL_CODE = '11200';

    public const AP_CONTROL_CODE = '21100';

    public function __construct(
        private readonly ResolveControlAccountAction $accounts,
        private readonly CreateJournalEntryAction $createJournal,
        private readonly ReverseDocumentJournalAction $reverseJournal,
    ) {}

    public function execute(int $revaluationId): FxRevaluation
    {
        return TransactionRetrier::run(function () use ($revaluationId): FxRevaluation {
            /** @var FxRevaluation $revaluation */
            $revaluation = FxRevaluation::query()->whereKey($revaluationId)->lockForUpdate()->firstOrFail();

            if ($revaluation->status !== FxRevaluation::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'fx.revaluation_invalid_status', 'fx.revaluation_invalid_status');
            }

            // Auto-reversal tanpa tanggal pembalik tidak boleh diam-diam dilewati.
            if ($revaluation->auto_reverse && $revaluation->reverse_date === null) {
                throw ApiErrorException::translated(422, 'fx.revaluation_reverse_date_invalid', 'fx.revaluation_reverse_date_invalid');
            }

            $lines = FxRevaluationLine::query()
                ->where('fx_revaluation_id', $revaluation->id)
                ->orderBy('id')
                ->get();

            $hasMovement = $lines->contains(
                fn (FxRevaluationLine $line): bool => bccomp((string) $line->unrealized_fx_gain_loss, '0.00', 2) !== 0,
            );

            if (! $hasMovement) {
                throw ApiErrorException::translated(422, 'fx.revaluation_no_lines', 'fx.revaluation_no_lines');
            }

            $date = $revaluation->revaluation_date->toDateString();
            $journalLines = $this->buildJournalLines($lines, $date);
            $this->assertJournalWithinBounds($journalLines);

            $journal = $this->createJournal->execute([
                'entry_date' => $date,
                'reference' => $revaluation->revaluation_number,
                'description' => "Revaluasi kurs {$revaluation->revaluation_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => FxRevaluation::class,
                'source_id' => $revaluation->id,
                'branch_id' => $revaluation->branch_id,
                'lines' => $journalLines,
            ]);

            $userId = Auth::id();
            $revaluation->forceFill([
                'status' => FxRevaluation::STATUS_POSTED,
                'journal_entry_id' => $journal->id,
                'posted_by' => $userId,
                'posted_at' => now(),
            ])->save();

            if ($revaluation->auto_reverse && $revaluation->reverse_date !== null) {
                $reversal = $this->reverseJournal->execute(
                    document: $revaluation,
                    reference: $revaluation->revaluation_number,
                    label: 'Revaluasi kurs',
                    entryDate: $revaluation->reverse_date->toDateString(),
                    journalEntryId: $journal->id,
                );

                $revaluation->forceFill([
                    'status' => FxRevaluation::STATUS_REVERSED,
                    'reversal_journal_entry_id' => $reversal?->id,
                    'reversed_by' => $userId,
                    'reversed_at' => now(),
                ])->save();
            }

            return $revaluation->load('lines');
        });
    }

    /**
     * Baris jurnal memakai string desimal eksak (bukan float). Akun GL di-resolve sekali per pemanggilan
     * dan hanya bila ada baris yang membutuhkannya. Baris bernilai 0.00 dilewati secara defensif.
     *
     * @param  Collection<int, FxRevaluationLine>  $lines
     * @return list<array{account_id: int, branch_id: int|null, debit: string, credit: string, memo: string}>
     */
    private function buildJournalLines(Collection $lines, string $date): array
    {
        /** @var array<string, Account> $accountCache */
        $accountCache = [];
        $journalLines = [];

        foreach ($lines as $line) {
            $signed = (string) $line->unrealized_fx_gain_loss;

            if (bccomp($signed, '0.00', 2) === 0) {
                continue;
            }

            $amount = ltrim($signed, '-');
            $isGain = bccomp($signed, '0.00', 2) > 0;
            $isAr = $line->source_type === FxRevaluationLine::SOURCE_AR_INVOICE;
            $controlCode = $isAr ? self::AR_CONTROL_CODE : self::AP_CONTROL_CODE;
            $fxSettingKey = $isGain ? 'fx_unrealized_gain_account_id' : 'fx_unrealized_loss_account_id';
            $memo = "Revaluasi {$line->document_number}";

            // Gain: AR naik (Dr AR) dan utang AP turun (Dr AP) -> keduanya didebit di akun kontrol.
            // Loss: kebalikannya. Akun selisih kurs selalu sisi lawan.
            $controlDebit = $isGain;

            $control = $accountCache[$controlCode] ??= $this->accounts->execute($controlCode, $date);
            $fx = $accountCache[$fxSettingKey] ??= $this->accounts->resolveFxAccount($fxSettingKey, $date);

            $journalLines[] = [
                'account_id' => $control->id,
                'branch_id' => $line->branch_id,
                'debit' => $controlDebit ? $amount : '0.00',
                'credit' => $controlDebit ? '0.00' : $amount,
                'memo' => $memo,
            ];

            $journalLines[] = [
                'account_id' => $fx->id,
                'branch_id' => $line->branch_id,
                'debit' => $controlDebit ? '0.00' : $amount,
                'credit' => $controlDebit ? $amount : '0.00',
                'memo' => $memo,
            ];
        }

        return $journalLines;
    }

    /**
     * Pertahanan terakhir: total debit/kredit jurnal tidak boleh melewati batas decimal(15,2).
     *
     * @param  list<array{debit: string, credit: string}>  $journalLines
     */
    private function assertJournalWithinBounds(array $journalLines): void
    {
        $debit = '0.00';
        $credit = '0.00';

        foreach ($journalLines as $line) {
            $debit = bcadd($debit, $line['debit'], 2);
            $credit = bcadd($credit, $line['credit'], 2);
        }

        if (
            bccomp($debit, FxRevaluationCalculator::MAX_JOURNAL_MONEY, 2) > 0
            || bccomp($credit, FxRevaluationCalculator::MAX_JOURNAL_MONEY, 2) > 0
        ) {
            throw ApiErrorException::translated(422, 'fx.revaluation_amount_overflow', 'fx.revaluation_amount_overflow');
        }
    }
}
