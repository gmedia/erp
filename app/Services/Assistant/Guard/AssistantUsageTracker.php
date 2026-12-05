<?php

namespace App\Services\Assistant\Guard;

use App\Models\AssistantUsageDaily;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pencatatan kuota harian Asisten (F0b-3, rancangan v4 §3.4, §6.6).
 *
 * Upsert + increment atomik: baris (user_id, date) dibuat bila belum ada lalu
 * kolom dijumlahkan di sisi database, sehingga aman terhadap giliran paralel.
 */
class AssistantUsageTracker
{
    public function recordTurn(int $userId, int $tokensIn, int $tokensOut, ?Carbon $date = null): AssistantUsageDaily
    {
        $day = ($date ?? now())->toDateString();

        return DB::transaction(function () use ($userId, $tokensIn, $tokensOut, $day) {
            // insertOrIgnore aman terhadap race: unique(user_id, date) menolak duplikasi.
            DB::table('assistant_usage_daily')->insertOrIgnore([
                'user_id' => $userId,
                'date' => $day,
                'requests' => 0,
                'tokens_in' => 0,
                'tokens_out' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Increment di sisi database (atomik, tanpa read-modify-write di PHP).
            DB::table('assistant_usage_daily')
                ->where('user_id', $userId)
                ->where('date', $day)
                ->update([
                    'requests' => DB::raw('requests + 1'),
                    'tokens_in' => DB::raw('tokens_in + ' . max(0, $tokensIn)),
                    'tokens_out' => DB::raw('tokens_out + ' . max(0, $tokensOut)),
                    'updated_at' => now(),
                ]);

            return AssistantUsageDaily::query()
                ->where('user_id', $userId)
                ->whereDate('date', $day)
                ->firstOrFail();
        });
    }

    public function dailyTokensForUser(int $userId, ?Carbon $date = null): int
    {
        $day = ($date ?? now())->toDateString();

        return (int) AssistantUsageDaily::query()
            ->where('user_id', $userId)
            ->whereDate('date', $day)
            ->selectRaw('COALESCE(SUM(tokens_in + tokens_out), 0) as total')
            ->value('total');
    }

    public function dailyTokensForInstallation(?Carbon $date = null): int
    {
        $day = ($date ?? now())->toDateString();

        return (int) AssistantUsageDaily::query()
            ->whereDate('date', $day)
            ->selectRaw('COALESCE(SUM(tokens_in + tokens_out), 0) as total')
            ->value('total');
    }

    /**
     * Budget <= 0 berarti tanpa batas.
     */
    public function hasExceededDailyBudget(int $userId, ?Carbon $date = null): bool
    {
        $budget = (int) Setting::get('assistant_daily_budget_units', 100000);

        if ($budget <= 0) {
            return false;
        }

        return $this->dailyTokensForUser($userId, $date) >= $budget;
    }
}
