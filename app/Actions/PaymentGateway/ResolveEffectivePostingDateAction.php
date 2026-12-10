<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\FiscalYear;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Menentukan tanggal pembukuan efektif untuk pelunasan payment gateway (T5B-PG-PR5, #1210).
 *
 * Pembayaran nyata yang terlambat dibukukan (webhook retry setelah periode ditutup) tidak boleh
 * memicu 422 `period_closings.posting_locked` dan badai retry penyedia. Tanggal asli dipakai bila
 * periodenya masih terbuka dan berada di tahun fiskal terbuka ber-CoA aktif; bila tidak, digeser ke
 * hari pertama periode terbuka berikutnya. Null = tidak ada periode terbuka di masa depan, sehingga
 * pemanggil wajib memarkir pembayaran ke karantina (`late_period_review`).
 */
class ResolveEffectivePostingDateAction
{
    /** Batas langkah pencarian maju (bulan), cukup untuk 10 tahun fiskal. */
    private const MAX_STEPS = 120;

    public function __construct(private readonly AssertPeriodOpenForPostingAction $periodGuard) {}

    public function execute(CarbonInterface|string $originalDate, int $companyId): ?string
    {
        $date = $originalDate instanceof CarbonInterface ? Carbon::instance($originalDate) : Carbon::parse($originalDate);
        $candidate = $date->setTimezone((string) config('app.timezone'))->startOfDay();

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $fiscalYear = $this->postableFiscalYear($candidate);

            if ($fiscalYear === null) {
                $next = FiscalYear::query()
                    ->open()
                    ->whereHas('activeCoaVersion')
                    ->where('start_date', '>', $candidate->toDateString())
                    ->orderBy('start_date')
                    ->first();

                if ($next === null) {
                    return null;
                }

                $candidate = Carbon::instance($next->start_date)->startOfDay();

                continue;
            }

            if (! $this->periodGuard->isLocked($fiscalYear->id, $candidate, $companyId)) {
                return $candidate->toDateString();
            }

            $candidate = $candidate->copy()->startOfMonth()->addMonth();
        }

        return null;
    }

    private function postableFiscalYear(Carbon $date): ?FiscalYear
    {
        return FiscalYear::query()
            ->open()
            ->whereHas('activeCoaVersion')
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->first();
    }
}
