<?php

namespace App\Services\Assistant\Tools;

use App\Models\CrmOpportunity;
use App\Models\User;
use App\Services\Assistant\PersonPseudonymizer;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Tool F1 Asisten: ringkasan pipeline CRM (agregat + peluang aktif teratas).
 *
 * Nama pemilik peluang dan nama kontak lead WAJIB disamarkan lewat
 * PersonPseudonymizer (token P1, P2, ...). Email dan telepon tidak pernah
 * diproyeksikan. Cakupan cabang memakai kolom branch_id langsung.
 */
final class CrmPipelineSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const DEFAULT_LIMIT = 5;

    private const MAX_LIMIT = 10;

    public function name(): string
    {
        return 'crm_pipeline_summary';
    }

    public function description(): string
    {
        return 'Summarize the CRM sales pipeline: opportunity count and expected value per stage, weighted value, '
            . 'won/lost/open totals, and a short list of the top open opportunities by expected value. '
            . 'Person names are pseudonymized.';
    }

    public function permissionsAny(): array
    {
        return ['crm_opportunity'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'stage' => [
                    'type' => 'string',
                    'enum' => CrmOpportunity::STAGES,
                    'description' => 'Optional stage filter, for example qualification or proposal.',
                ],
                'status' => [
                    'type' => 'string',
                    'enum' => CrmOpportunity::STATUSES,
                    'description' => 'Optional status filter: open, won or lost.',
                ],
                'branch_id' => $this->branchIdProperty(),
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'description' => 'Maximum number of top opportunities to return (1-10, default 5).',
                ],
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->assertPositiveBranchId($args);

        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $limit = min(max((int) ($args['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        // Awalan CRM_P: token tidak pernah cocok dengan regex P\d+ milik orkestrator (lihat PersonPseudonymizer).
        $pseudonymizer = new PersonPseudonymizer(prefix: 'CRM_P');

        $byStage = $this->scopedAggregate($branchId, $args, $user)
            ->select('stage')
            ->selectRaw(
                'COUNT(*) as opportunity_count, COALESCE(SUM(expected_amount), 0) as expected_total, '
                . 'COALESCE(SUM(expected_amount * probability / 100), 0) as weighted_total',
            )
            ->groupBy('stage')
            ->orderBy('stage')
            ->get()
            ->map(fn (object $row): array => [
                'stage' => (string) $row->stage,
                'count' => (int) $row->opportunity_count,
                'total_expected_value' => $this->formatMoney($row->expected_total),
                'weighted_value' => $this->formatMoney($row->weighted_total),
            ])
            ->values()
            ->all();

        $totals = $this->scopedAggregate($branchId, $args, $user)
            ->selectRaw(
                'COUNT(*) as opportunity_count, COALESCE(SUM(expected_amount), 0) as expected_total, '
                . 'COALESCE(SUM(expected_amount * probability / 100), 0) as weighted_total, '
                . "SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END) as won_count, "
                . "SUM(CASE WHEN status = 'lost' THEN 1 ELSE 0 END) as lost_count, "
                . "SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open_count",
            )
            ->first() ?? (object) [
                'opportunity_count' => 0,
                'expected_total' => 0,
                'weighted_total' => 0,
                'won_count' => 0,
                'lost_count' => 0,
                'open_count' => 0,
            ];

        $topOpportunities = $this->scopedQuery($branchId, $args, $user)
            ->with(['owner:id,name', 'lead:id,contact_name,company_name'])
            ->where('status', CrmOpportunity::STATUS_OPEN)
            ->orderByDesc('expected_amount')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        // Daftarkan semua nama orang lebih dulu (registerNames) agar token konsisten di seluruh baris.
        $personNames = $this->collectPersonNames($topOpportunities);
        $pseudonymizer->maskArray([], $personNames);

        $top = $topOpportunities
            ->map(fn (CrmOpportunity $opportunity): array => $this->projectOpportunity($opportunity, $pseudonymizer, $personNames))
            ->values()
            ->all();

        return new ToolInvocationResult(
            data: [
                'branch_id' => $branchId,
                'by_stage' => $byStage,
                'totals' => [
                    'opportunity_count' => (int) $totals->opportunity_count,
                    'expected_total' => $this->formatMoney($totals->expected_total),
                    'weighted_total' => $this->formatMoney($totals->weighted_total),
                    'won_count' => (int) $totals->won_count,
                    'lost_count' => (int) $totals->lost_count,
                    'open_count' => (int) $totals->open_count,
                ],
                'top_opportunities' => $top,
            ],
            rowCount: count($byStage) + count($top),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Query Eloquent untuk peluang: cabang, dan filter stage/status bila diminta.
     *
     * @param  array<string, mixed>  $args
     * @return Builder<CrmOpportunity>
     */
    private function scopedQuery(?int $branchId, array $args, User $user): Builder
    {
        return $this->applyFilters(CrmOpportunity::query(), $branchId, $args, $user);
    }

    /**
     * Query agregat (tanpa hidrasi model): cabang, dan filter stage/status bila diminta.
     *
     * @param  array<string, mixed>  $args
     */
    private function scopedAggregate(?int $branchId, array $args, User $user): QueryBuilder
    {
        return $this->applyFilters(DB::table('crm_opportunities'), $branchId, $args, $user);
    }

    /**
     * @template TBuilder of Builder|QueryBuilder
     *
     * @param  TBuilder  $query
     * @param  array<string, mixed>  $args
     * @return TBuilder
     */
    private function applyFilters(Builder|QueryBuilder $query, ?int $branchId, array $args, User $user): Builder|QueryBuilder
    {
        $this->scopeToUserCompany($query, $user, 'crm_opportunities.company_id');

        return $query
            ->when($branchId !== null, fn (Builder|QueryBuilder $q) => $q->where('branch_id', $branchId))
            ->when(isset($args['stage']) && $args['stage'] !== '', fn (Builder|QueryBuilder $q) => $q->where('stage', (string) $args['stage']))
            ->when(isset($args['status']) && $args['status'] !== '', fn (Builder|QueryBuilder $q) => $q->where('status', (string) $args['status']));
    }

    /**
     * Kumpulkan nama owner dan contact lead non-kosong (sudah di-trim) dari seluruh peluang.
     *
     * @param  iterable<CrmOpportunity>  $opportunities
     * @return list<string>
     */
    private function collectPersonNames(iterable $opportunities): array
    {
        $names = [];

        foreach ($opportunities as $opportunity) {
            foreach ([$opportunity->owner?->name, $opportunity->lead?->contact_name] as $raw) {
                $name = trim((string) $raw);

                if ($name !== '') {
                    $names[$name] = $name;
                }
            }
        }

        return array_values($names);
    }

    /**
     * Proyeksi peluang. Seluruh field teks di-mask (termasuk judul dan nama perusahaan), sehingga nama
     * orang yang muncul di field bebas tetap tersamarkan. Nama kosong setelah trim menjadi null.
     *
     * @param  list<string>  $personNames
     * @return array<string, mixed>
     */
    private function projectOpportunity(CrmOpportunity $opportunity, PersonPseudonymizer $pseudonymizer, array $personNames): array
    {
        $ownerName = trim((string) $opportunity->owner?->name);
        $contactName = trim((string) $opportunity->lead?->contact_name);

        $masked = $pseudonymizer->maskArray([
            'title' => ToolInvocationResult::truncateUntrustedText($opportunity->title),
            'company_name' => ToolInvocationResult::truncateUntrustedText($opportunity->lead?->company_name),
            'owner_name' => $ownerName,
            'contact_name' => $contactName,
        ], $personNames);

        return [
            'opportunity_number' => (string) $opportunity->opportunity_number,
            'title' => (string) $masked['title'],
            'stage' => (string) $opportunity->stage,
            'status' => (string) $opportunity->status,
            'probability' => (int) $opportunity->probability,
            'expected_value' => $this->formatMoney($opportunity->expected_amount),
            'currency' => (string) $opportunity->currency,
            'expected_close_date' => $opportunity->expected_close_date?->toDateString(),
            'company_name' => (string) $masked['company_name'],
            'owner_name' => $masked['owner_name'] === '' ? null : (string) $masked['owner_name'],
            'contact_name' => $masked['contact_name'] === '' ? null : (string) $masked['contact_name'],
        ];
    }
}
