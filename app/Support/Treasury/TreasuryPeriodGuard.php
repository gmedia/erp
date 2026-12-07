<?php

namespace App\Support\Treasury;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\FiscalYear;

/**
 * Penjaga periode tutup untuk jurnal Treasury (T3B-PR2, #1049).
 *
 * Satu sumber kebenaran untuk seluruh Action Treasury: tanggal jurnal dicocokkan ke tahun fiskal,
 * lalu periode diverifikasi lewat AssertPeriodOpenForPostingAction. Tanggal di luar tahun fiskal
 * tidak diperiksa (sama dengan perilaku sebelumnya).
 */
final class TreasuryPeriodGuard
{
    public static function assertOpen(AssertPeriodOpenForPostingAction $periodGuard, string $entryDate, ?int $companyId = null, ?int $branchId = null): void
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->value('id');

        if ($fiscalYearId !== null) {
            $periodGuard->execute((int) $fiscalYearId, $entryDate, $companyId, $branchId);
        }
    }
}
