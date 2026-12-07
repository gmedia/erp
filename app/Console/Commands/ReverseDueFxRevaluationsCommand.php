<?php

namespace App\Console\Commands;

use App\Actions\Currency\ReverseFxRevaluationAction;
use App\Http\Requests\Currency\SaveFxRevaluationRequest;
use App\Models\FxRevaluation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Membalik revaluasi posted yang sudah jatuh tempo (reverse_date <= tanggal acuan). Idempoten:
 * revaluasi yang sudah punya jurnal pembalik dilewati.
 */
class ReverseDueFxRevaluationsCommand extends Command
{
    protected $signature = 'fx:reverse-due-revaluations {--date= : Tanggal acuan YYYY-MM-DD (default: hari ini)}';

    protected $description = 'Balik revaluasi kurs posted yang sudah jatuh tempo pembalikannya';

    public function handle(ReverseFxRevaluationAction $reverse): int
    {
        $asOf = $this->option('date');
        $asOfDate = is_string($asOf) && $asOf !== ''
            ? $asOf
            : Carbon::today()->toDateString();

        if (! SaveFxRevaluationRequest::isCalendarDate($asOfDate)) {
            $this->error('Format --date harus YYYY-MM-DD.');

            return self::INVALID;
        }

        $dueIds = FxRevaluation::query()
            ->where('status', FxRevaluation::STATUS_POSTED)
            ->whereNull('reversal_journal_entry_id')
            ->whereNotNull('reverse_date')
            ->whereDate('reverse_date', '<=', $asOfDate)
            ->orderBy('id')
            ->pluck('id');

        $failed = 0;

        foreach ($dueIds as $id) {
            try {
                $reverse->execute((int) $id, null);
                $this->info("Revaluasi #{$id} dibalik.");
            } catch (Throwable $exception) {
                $failed++;
                $this->error("Revaluasi #{$id} gagal: {$exception->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
