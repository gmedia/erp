<?php

namespace App\Actions\Currency;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\FxRevaluation;
use App\Models\FxRevaluationLine;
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
     * @param  Collection<int, FxRevaluationLine>  $lines
     * @return list<array{account_id: int, branch_id: int|null, debit: float, credit: float, memo: string}>
     */
    private function buildJournalLines(Collection $lines, string $date): array
    {
        $arAccount = $this->accounts->execute(self::AR_CONTROL_CODE, $date);
        $apAccount = $this->accounts->execute(self::AP_CONTROL_CODE, $date);
        $journalLines = [];

        foreach ($lines as $line) {
            $amount = (float) ltrim((string) $line->unrealized_fx_gain_loss, '-');
            $isGain = bccomp((string) $line->unrealized_fx_gain_loss, '0.00', 2) > 0;
            $isAr = $line->source_type === FxRevaluationLine::SOURCE_AR_INVOICE;
            $control = $isAr ? $arAccount : $apAccount;
            $memo = "Revaluasi {$line->document_number}";

            // Gain: AR naik (Dr AR) dan utang AP turun (Dr AP) -> keduanya didebit di akun kontrol.
            // Loss: kebalikannya. Akun selisih kurs selalu sisi lawan.
            $controlDebit = $isGain;

            $journalLines[] = [
                'account_id' => $control->id,
                'branch_id' => $line->branch_id,
                'debit' => $controlDebit ? $amount : 0.0,
                'credit' => $controlDebit ? 0.0 : $amount,
                'memo' => $memo,
            ];

            $fxAccount = $this->fxAccountFor($isGain, $date);
            $journalLines[] = [
                'account_id' => $fxAccount->id,
                'branch_id' => $line->branch_id,
                'debit' => $controlDebit ? 0.0 : $amount,
                'credit' => $controlDebit ? $amount : 0.0,
                'memo' => $memo,
            ];
        }

        return $journalLines;
    }

    private function fxAccountFor(bool $isGain, string $date): Account
    {
        return $this->accounts->resolveFxAccount(
            $isGain ? 'fx_unrealized_gain_account_id' : 'fx_unrealized_loss_account_id',
            $date,
        );
    }
}
