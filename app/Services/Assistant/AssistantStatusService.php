<?php

namespace App\Services\Assistant;

use App\Assistant\AssistantSettings;
use App\Models\AssistantMessage;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Guard\AssistantUsageTracker;

/**
 * Status Asisten untuk `GET /api/assistant/status` (rancangan v4 §3.5, §6.5).
 *
 * Tidak pernah memanggil `Auth::*`: pengguna selalu diterima sebagai argumen,
 * sehingga layanan ini aman dipakai dari job/command tanpa sesi.
 */
class AssistantStatusService
{
    /**
     * Jumlah maksimum saran pertanyaan yang dikembalikan.
     */
    public const MAX_SUGGESTED_PROMPTS = 6;

    /** Ambang soft-warning kuota harian (80%). */
    public const BUDGET_WARNING_RATIO = 0.8;

    public function __construct(
        private readonly AssistantUsageTracker $usage,
    ) {}

    /**
     * @return array{
     *     enabled: bool,
     *     mode: string,
     *     supports_tools: bool,
     *     quota: array{
     *         daily_budget_units: int,
     *         used_today: int,
     *         remaining: int|null,
     *         exceeded: bool,
     *         installation_used_today: int,
     *         budget_warning: bool,
     *         budget_utilization_percent: float,
     *     },
     *     suggested_prompts: list<array{key: string, category: string, label: string}>,
     *     queued_overdue_count: int|null,
     * }
     */
    public function forUser(User $user, string $locale = 'id'): array
    {
        $employee = $user->employee;
        $budget = (int) Setting::get('assistant_daily_budget_units', 100000);
        $usedToday = $this->usage->dailyTokensForUser($user->id);

        return [
            'enabled' => (bool) Setting::get('assistant_enabled', false),
            'mode' => $this->resolveMode(),
            'supports_tools' => (bool) Setting::get('assistant_supports_tools', false),
            'quota' => [
                'daily_budget_units' => $budget,
                'used_today' => $usedToday,
                'remaining' => $budget > 0 ? max(0, $budget - $usedToday) : null,
                'exceeded' => $this->usage->hasExceededDailyBudget($user->id),
                'installation_used_today' => $this->usage->dailyTokensForInstallation(),
                'budget_warning' => $this->budgetWarning($budget, $usedToday),
                'budget_utilization_percent' => $this->budgetUtilizationPercent($budget, $usedToday),
            ],
            'suggested_prompts' => $this->suggestedPrompts($employee, $locale === 'en' ? 'en' : 'id'),
            'queued_overdue_count' => ($employee?->hasPermission('assistant.admin') ?? false)
                ? $this->queuedOverdueCount()
                : null,
        ];
    }

    private function queuedOverdueCount(): int
    {
        return (int) AssistantMessage::query()
            ->where('role', AssistantMessage::ROLE_ASSISTANT)
            ->where('status', AssistantMessage::STATUS_QUEUED)
            ->where('created_at', '<', now()->subSeconds(60))
            ->count();
    }

    /**
     * Soft-warning: aktif bila budget terbatas dan pemakaian sudah >= 80%. Budget <= 0 = tanpa batas.
     */
    private function budgetWarning(int $budget, int $usedToday): bool
    {
        if ($budget <= 0) {
            return false;
        }

        return $usedToday / $budget >= self::BUDGET_WARNING_RATIO;
    }

    /**
     * Persentase pemakaian, dibulatkan 1 desimal. 0.0 bila tanpa batas.
     */
    private function budgetUtilizationPercent(int $budget, int $usedToday): float
    {
        if ($budget <= 0) {
            return 0.0;
        }

        return round($usedToday / $budget * 100, 1);
    }

    private function resolveMode(): string
    {
        $mode = (string) Setting::get('assistant_mode', AssistantSettings::MODE_OFF);

        return in_array($mode, [
            AssistantSettings::MODE_OFF,
            AssistantSettings::MODE_GUIDE_ONLY,
            AssistantSettings::MODE_LLM,
        ], true) ? $mode : AssistantSettings::MODE_OFF;
    }

    /**
     * Saran diurutkan dari panduan umum, lalu modul sesuai izin, dan dipotong ke batas maksimum.
     *
     * @return list<array{key: string, category: string, label: string}>
     */
    private function suggestedPrompts(?Employee $employee, string $locale): array
    {
        $candidates = [
            ['guide', 'guide', 'Bagaimana cara memakai ERP ini?', 'How do I use this ERP?', null],
            ['my_approvals', 'approval', 'Apa saja persetujuan saya yang menunggu?', 'What approvals are waiting for me?', null],
            ['month_end_close_readiness', 'finance', 'Apakah periode ini siap ditutup? Tampilkan kesiapan tutup buku.', 'Is this month ready to close? Show the month-end close readiness briefing.', 'period_closing'],
            ['executive_cash_aging_digest', 'finance', 'Berikan ringkasan eksekutif kas serta aging piutang dan utang.', 'Give an executive digest of cash and AR/AP aging.', 'aging_dashboard'],
            ['my_vehicle_loans', 'vehicle_loan', 'Bagaimana status peminjaman kendaraan saya?', 'What is the status of my vehicle loans?', 'vehicle_loan'],
            ['stock_on_hand', 'stock', 'Berapa stok barang yang tersedia saat ini?', 'How much stock is currently on hand?', 'stock_monitor'],
            ['aging_summary', 'finance', 'Tampilkan ringkasan aging piutang dan utang.', 'Show the AR and AP aging summary.', 'aging_dashboard'],
            ['asset_guide', 'asset', 'Bagaimana cara mencari data aset?', 'How do I look up asset data?', 'asset'],
            ['purchase_order_status', 'purchasing', 'Bagaimana status purchase order terbaru?', 'What is the latest purchase order status?', 'purchase_order'],
            ['ar_due', 'finance', 'Piutang apa yang sudah jatuh tempo?', 'Which receivables are overdue?', 'ar_outstanding_report'],
            ['ap_due', 'finance', 'Utang apa yang sudah jatuh tempo?', 'Which payables are overdue?', 'ap_outstanding_report'],
        ];

        $prompts = [];

        foreach ($candidates as [$key, $category, $labelId, $labelEn, $permission]) {
            if ($permission !== null && ! $employee?->hasPermission($permission)) {
                continue;
            }

            $prompts[] = [
                'key' => $key,
                'category' => $category,
                'label' => $locale === 'en' ? $labelEn : $labelId,
            ];

            if (count($prompts) >= self::MAX_SUGGESTED_PROMPTS) {
                break;
            }
        }

        return $prompts;
    }
}
