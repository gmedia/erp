<?php

namespace App\Support\Intercompany;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\FiscalYear;
use App\Models\IntercompanyTransaction;

/**
 * Penjaga periode untuk jalur intercompany (T4D-PR4, #1093): KEDUA perusahaan harus berperiode
 * terbuka pada tanggal yang sama. Dijalankan SEBELUM jurnal pertama dibuat, sehingga periode
 * tertutup di salah satu entitas menggagalkan seluruh dokumen tanpa jurnal sebagian.
 */
final class IntercompanyPeriodGuard
{
    public static function assertBothOpen(
        AssertPeriodOpenForPostingAction $periodGuard,
        IntercompanyTransaction $transaction,
        string $date,
    ): void {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->value('id');

        // Tanggal di luar tahun fiskal ditolak oleh CreateJournalEntryAction (422) di dalam transaksi yang sama.
        if ($fiscalYearId === null) {
            return;
        }

        foreach ([(int) $transaction->source_company_id, (int) $transaction->target_company_id] as $companyId) {
            $periodGuard->execute((int) $fiscalYearId, $date, $companyId);
        }
    }
}
