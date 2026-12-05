<?php

namespace App\Services\Assistant;

use App\Models\AssistantUsageDaily;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan pemakaian Asisten untuk `GET /api/assistant/admin/usage` (rancangan v4 §6.6, §8).
 *
 * Hanya membaca metadata numerik: `assistant_usage_daily` dan kolom agregat
 * `assistant_tool_calls`. Kolom teks (`assistant_messages.content`,
 * `assistant_conversations.title`, `assistant_feedback.comment`) dan
 * `assistant_tool_calls.arguments` TIDAK pernah dikueri di sini.
 */
class AssistantAdminUsageService
{
    public const MIN_DAYS = 1;

    public const MAX_DAYS = 90;

    /**
     * @return array{
     *     range: array{from: string, to: string, days: int},
     *     totals: array{requests: int, tokens_in: int, tokens_out: int, active_users: int, estimated_cost: float|null},
     *     daily: list<array{date: string, requests: int, tokens_in: int, tokens_out: int, estimated_cost: float|null}>,
     *     tools: list<array{tool: string, total: int, ok: int, denied: int, error: int, avg_duration_ms: int|null}>,
     *     pricing: array{input_per_million: float|null, output_per_million: float|null},
     * }
     */
    public function summary(int $days = 30): array
    {
        $days = max(self::MIN_DAYS, min(self::MAX_DAYS, $days));

        $to = now()->startOfDay();
        $from = $to->copy()->subDays($days - 1);
        $pricing = $this->pricing();

        $daily = $this->dailyBreakdown($from, $to, $pricing);
        $totals = $this->totals($daily, $from, $to, $pricing);

        return [
            'range' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $days,
            ],
            'totals' => $totals,
            'daily' => $daily,
            'tools' => $this->toolStats($from),
            'pricing' => [
                'input_per_million' => $pricing['input'],
                'output_per_million' => $pricing['output'],
            ],
        ];
    }

    /**
     * Harga hanya dibaca dari Setting. Nilai kosong/non-numerik/<=0 dianggap tidak ada.
     *
     * @return array{input: float|null, output: float|null}
     */
    private function pricing(): array
    {
        return [
            'input' => $this->positivePrice('assistant_price_input_per_million'),
            'output' => $this->positivePrice('assistant_price_output_per_million'),
        ];
    }

    private function positivePrice(string $key): ?float
    {
        $raw = trim((string) Setting::get($key, ''));

        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $value = (float) $raw;

        return $value > 0 ? $value : null;
    }

    /**
     * @param  array{input: float|null, output: float|null}  $pricing
     * @return list<array{date: string, requests: int, tokens_in: int, tokens_out: int, estimated_cost: float|null}>
     */
    private function dailyBreakdown(Carbon $from, Carbon $to, array $pricing): array
    {
        $rows = AssistantUsageDaily::query()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('date, SUM(requests) as requests, SUM(tokens_in) as tokens_in, SUM(tokens_out) as tokens_out')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy(fn (AssistantUsageDaily $row) => $row->date->toDateString());

        $result = [];

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            /** @var AssistantUsageDaily|null $row */
            $row = $rows->get($key);

            $tokensIn = (int) ($row->tokens_in ?? 0);
            $tokensOut = (int) ($row->tokens_out ?? 0);

            $result[] = [
                'date' => $key,
                'requests' => (int) ($row->requests ?? 0),
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'estimated_cost' => $this->cost($tokensIn, $tokensOut, $pricing),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{date: string, requests: int, tokens_in: int, tokens_out: int, estimated_cost: float|null}>  $daily
     * @param  array{input: float|null, output: float|null}  $pricing
     * @return array{requests: int, tokens_in: int, tokens_out: int, active_users: int, estimated_cost: float|null}
     */
    private function totals(array $daily, Carbon $from, Carbon $to, array $pricing): array
    {
        $requests = 0;
        $tokensIn = 0;
        $tokensOut = 0;

        foreach ($daily as $row) {
            $requests += $row['requests'];
            $tokensIn += $row['tokens_in'];
            $tokensOut += $row['tokens_out'];
        }

        $activeUsers = (int) AssistantUsageDaily::query()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->where('requests', '>', 0)
            ->distinct('user_id')
            ->count('user_id');

        $hasPrice = $pricing['input'] !== null || $pricing['output'] !== null;

        return [
            'requests' => $requests,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'active_users' => $activeUsers,
            'estimated_cost' => $hasPrice ? $this->cost($tokensIn, $tokensOut, $pricing) : null,
        ];
    }

    /**
     * Estimasi biaya; null bila kedua harga kosong. Bila hanya satu sisi terisi,
     * sisi yang kosong dihitung 0.
     *
     * @param  array{input: float|null, output: float|null}  $pricing
     */
    private function cost(int $tokensIn, int $tokensOut, array $pricing): ?float
    {
        if ($pricing['input'] === null && $pricing['output'] === null) {
            return null;
        }

        $input = ($pricing['input'] ?? 0.0) * $tokensIn / 1_000_000;
        $output = ($pricing['output'] ?? 0.0) * $tokensOut / 1_000_000;

        return round($input + $output, 6);
    }

    /**
     * Statistik per tool hanya dari kolom metadata (tanpa `arguments`).
     *
     * @return list<array{tool: string, total: int, ok: int, denied: int, error: int, avg_duration_ms: int|null}>
     */
    private function toolStats(Carbon $from): array
    {
        $rows = DB::table('assistant_tool_calls')
            ->where('created_at', '>=', $from->copy()->startOfDay())
            ->selectRaw(
                'tool, COUNT(*) AS total, '
                . 'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS ok, '
                . 'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS denied, '
                . 'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS error, '
                . 'AVG(duration_ms) AS avg_duration_ms',
                ['ok', 'denied', 'error'],
            )
            ->groupBy('tool')
            ->orderBy('tool')
            ->get();

        return $rows
            ->map(fn (object $row): array => [
                'tool' => (string) $row->tool,
                'total' => (int) $row->total,
                'ok' => (int) $row->ok,
                'denied' => (int) $row->denied,
                'error' => (int) $row->error,
                'avg_duration_ms' => $row->avg_duration_ms === null ? null : (int) round((float) $row->avg_duration_ms),
            ])
            ->values()
            ->all();
    }
}
