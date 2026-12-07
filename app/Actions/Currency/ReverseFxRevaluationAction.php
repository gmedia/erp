<?php

namespace App\Actions\Currency;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Currency\SaveFxRevaluationRequest;
use App\Models\FxRevaluation;
use App\Support\Database\TransactionRetrier;
use DateTimeImmutable;
use Illuminate\Support\Facades\Auth;

/**
 * Membalik revaluasi yang sudah diposting (T2A-PR5, #1031). Jurnal pembalik membalik seluruh baris asli
 * termasuk branch_id per baris, sehingga baris 1999-IBC ikut terbalik persis.
 */
class ReverseFxRevaluationAction
{
    public function __construct(
        private readonly ReverseDocumentJournalAction $reverseJournal,
    ) {}

    /**
     * Tanggal pembalik: input > reverse_date tersimpan > hari setelah revaluasi. Wajib tanggal kalender valid
     * dan setelah tanggal revaluasi. Parsing ketat (createFromFormat), bukan Carbon::parse.
     */
    public static function resolveReverseDate(FxRevaluation $revaluation, ?string $reverseDate): string
    {
        $target = $reverseDate
            ?? $revaluation->reverse_date?->toDateString()
            ?? $revaluation->revaluation_date->copy()->addDay()->toDateString();

        if (! SaveFxRevaluationRequest::isCalendarDate($target)) {
            throw ApiErrorException::translated(422, 'fx.revaluation_date_invalid', 'fx.revaluation_date_invalid');
        }

        $targetDate = DateTimeImmutable::createFromFormat('!Y-m-d', $target);
        $revaluationDate = DateTimeImmutable::createFromFormat('!Y-m-d', $revaluation->revaluation_date->toDateString());

        if ($targetDate <= $revaluationDate) {
            throw ApiErrorException::translated(422, 'fx.revaluation_reverse_date_invalid', 'fx.revaluation_reverse_date_invalid');
        }

        return $target;
    }

    public function execute(int $revaluationId, ?string $reverseDate = null): FxRevaluation
    {
        return TransactionRetrier::run(function () use ($revaluationId, $reverseDate): FxRevaluation {
            /** @var FxRevaluation $revaluation */
            $revaluation = FxRevaluation::query()->whereKey($revaluationId)->lockForUpdate()->firstOrFail();

            if (
                $revaluation->status !== FxRevaluation::STATUS_POSTED
                || $revaluation->reversal_journal_entry_id !== null
                || $revaluation->journal_entry_id === null
            ) {
                throw ApiErrorException::translated(422, 'fx.revaluation_invalid_status', 'fx.revaluation_invalid_status');
            }

            $targetDate = self::resolveReverseDate($revaluation, $reverseDate);

            $reversal = $this->reverseJournal->execute(
                document: $revaluation,
                reference: $revaluation->revaluation_number,
                label: 'Revaluasi kurs',
                entryDate: $targetDate,
                journalEntryId: $revaluation->journal_entry_id,
            );

            $revaluation->forceFill([
                'reverse_date' => $targetDate,
                'status' => FxRevaluation::STATUS_REVERSED,
                'reversal_journal_entry_id' => $reversal?->id,
                'reversed_by' => Auth::id(),
                'reversed_at' => now(),
            ])->save();

            return $revaluation->load('lines');
        });
    }
}
