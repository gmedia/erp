<?php

namespace App\Actions\Consolidation;

use App\Exceptions\ApiErrorException;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\IntercompanyInventoryLotLedger;
use App\Services\Consolidation\ConsolidationReportService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Auth;

/**
 * Hitung ulang laporan sebuah run dari `rate_snapshots` yang SUDAH dibekukan (T4D-PR5, #1098):
 * baris eliminasi otomatis diganti, eliminasi manual tetap diterapkan, lalu snapshot laporan dan
 * ringkasan disimpan. Kurs tidak pernah dibaca ulang dari `exchange_rates`.
 */
class RecomputeConsolidationAction
{
    public function __construct(private readonly ConsolidationReportService $reports) {}

    public function execute(ConsolidationRun $run): ConsolidationRun
    {
        return TransactionRetrier::run(function () use ($run): ConsolidationRun {
            // Kunci baris run lebih dulu, lalu cek ulang status di bawah lock (anti-TOCTOU terhadap `lock`).
            $run = ConsolidationRun::query()->lockForUpdate()->findOrFail($run->id);

            if ($run->isLocked()) {
                throw ApiErrorException::translated(422, 'consolidation.run_locked', 'consolidation.run_locked');
            }

            $run->load('fiscalYear');
            $bookCode = BookQueryScope::normalizeBookCode($run->book_code);
            $manual = $run->eliminations()->where('is_automatic', false)->orderBy('id')->get()->all();

            $built = $this->reports->build(
                $run,
                $this->reports->translateEntities($run, $bookCode),
                $manual,
                $bookCode,
            );

            $run->eliminations()->where('is_automatic', true)->delete();
            foreach ($built['automatic'] as $elimination) {
                ConsolidationElimination::query()->create([
                    ...$elimination,
                    'consolidation_run_id' => $run->id,
                    'created_by' => Auth::id(),
                ]);
            }

            $evaluatedLotIds = $built['evaluated_lot_ids'];
            if ($evaluatedLotIds !== []) {
                IntercompanyInventoryLotLedger::query()
                    ->whereIn('id', $evaluatedLotIds)
                    ->whereNull('locked_consolidation_run_id')
                    ->update(['locked_consolidation_run_id' => $run->id]);
            }

            $run->update([
                'summary_json' => $built['summary'],
                'report_snapshot_json' => $built['report'],
            ]);

            return $run->refresh();
        }, 'concurrency.conflict');
    }
}
