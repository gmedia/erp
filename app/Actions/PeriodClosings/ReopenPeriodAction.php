<?php

namespace App\Actions\PeriodClosings;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Services\Accounting\GlPeriodicBalanceRollupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReopenPeriodAction
{
    public function execute(PeriodClosing $periodClosing): PeriodClosing
    {
        return DB::transaction(function () use ($periodClosing): PeriodClosing {
            $locked = PeriodClosing::query()
                ->whereKey($periodClosing->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isClosed()) {
                throw ValidationException::withMessages([
                    'status' => 'Only closed periods can be reopened.',
                ]);
            }

            $originalId = $locked->closing_journal_entry_id;

            if ($originalId) {
                $original = JournalEntry::query()->findOrFail($originalId);

                app(ReverseDocumentJournalAction::class)->execute(
                    $locked,
                    'PC-' . $locked->id . '-REOPEN',
                    'Penutup Periode',
                    $original->entry_date->toDateString(),
                    'closing',
                    $originalId,
                    isPeriodClosingEntry: true,
                );
            }

            $locked->update([
                'status' => 'reopened',
                'reopened_by' => auth()->id(),
                'reopened_at' => now(),
            ]);

            app(GlPeriodicBalanceRollupService::class)->invalidateForClosing($locked);

            return $locked->refresh()->load([
                'fiscalYear',
                'closingJournalEntry',
                'retainedEarningsAccount',
                'closedBy',
                'reopenedBy',
                'creator',
            ]);
        });
    }
}
