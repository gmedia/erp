<?php

namespace App\Actions\Wms;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LandedCost;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Batal landed cost `posted -> cancelled` (T2B-PR7, #1015).
 *
 * Membalik nilai stok (`landed_cost_reversal`, average cost kembali ke nilai sebelum posting) dan
 * membuat jurnal pembalik dari jurnal asli. Tanggal pembalik = hari ini (pola pembatalan dokumen).
 */
class CancelLandedCostAction
{
    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(LandedCost $landedCost, ?int $cancelledBy = null): LandedCost
    {
        return TransactionRetrier::run(function () use ($landedCost, $cancelledBy): LandedCost {
            /** @var LandedCost $locked */
            $locked = LandedCost::query()->whereKey($landedCost->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== LandedCost::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_not_posted', 'wms.landed_cost_not_posted');
            }

            $this->assertTodayPeriodOpen();

            $this->stockPosting->reverseLandedCost($locked);

            $this->reverseJournalFor($locked);

            $locked->forceFill([
                'status' => LandedCost::STATUS_CANCELLED,
                'cancelled_by' => $cancelledBy ?? Auth::id(),
                'cancelled_at' => Carbon::now(),
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function assertTodayPeriodOpen(): void
    {
        $today = Carbon::now();
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $today->toDateString())
            ->where('end_date', '>=', $today->toDateString())
            ->value('id');

        if ($fiscalYearId !== null) {
            $this->periodGuard->execute((int) $fiscalYearId, $today->toDateString());
        }
    }

    /**
     * Jurnal asli dicari lewat source (LandedCost). Tidak ada jurnal (mis. tanpa baris kredit) -> lewati.
     */
    private function reverseJournalFor(LandedCost $landedCost): void
    {
        $journalEntryId = JournalEntry::query()
            ->where('source_type', LandedCost::class)
            ->where('source_id', $landedCost->id)
            ->where('status', 'posted')
            ->orderBy('id')
            ->value('id');

        if ($journalEntryId === null) {
            return;
        }

        $this->reverseJournal->execute(
            $landedCost,
            $landedCost->landed_cost_number,
            'Landed Cost',
            journalEntryId: (int) $journalEntryId,
        );
    }
}
