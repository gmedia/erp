<?php

namespace App\Actions\PettyCash;

use App\Models\PettyCashFund;

/**
 * Ringkasan pengisian ulang dana kas kecil (T3B-PR1, #1036). Seluruh selisih memakai BCMath.
 *
 * `replenish_amount` = imprest_limit - current_balance (tidak negatif). Nilai pengisian yang
 * diajukan tidak boleh melampaui jumlah ini (diuji saat posting replenishment).
 */
class PettyCashReplenishmentSummaryAction
{
    private const SCALE = 2;

    /**
     * @return array<string, string|bool>
     */
    public function execute(PettyCashFund $fund): array
    {
        $balance = (string) $fund->current_balance;
        $limit = (string) $fund->imprest_limit;

        $shortfall = bccomp($limit, $balance, self::SCALE) > 0
            ? bcsub($limit, $balance, self::SCALE)
            : '0.00';

        return [
            'imprest_limit' => $limit,
            'current_balance' => $balance,
            'replenish_amount' => $shortfall,
            'needs_replenishment' => bccomp($shortfall, '0.00', self::SCALE) > 0,
        ];
    }
}
