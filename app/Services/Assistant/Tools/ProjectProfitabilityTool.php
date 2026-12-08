<?php

namespace App\Services\Assistant\Tools;

use App\Actions\Projects\IndexProjectProfitabilityReportAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\Project;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use App\Services\Projects\ProjectProfitabilityService;
use App\Support\Access\BranchScopeResolver;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan profitabilitas proyek (agregat murni, read-only; T4C-PR6, #1120).
 *
 * Mengembalikan jumlah proyek per status serta total nilai kontrak, anggaran, biaya aktual (tenaga kerja dan
 * beban langsung), pendapatan diakui, dan margin kotor. TIDAK pernah memproyeksikan nomor/nama proyek, nama
 * pelanggan, atau nama karyawan; hanya angka gabungan. Angka berasal dari ProjectProfitabilityService::totals()
 * (BCMath murni, sama dengan laporan) sehingga tidak bisa berbeda dari halaman laporan.
 */
final class ProjectProfitabilityTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public function __construct(
        private readonly ProjectProfitabilityService $profitability,
        private readonly IndexProjectProfitabilityReportAction $report,
    ) {}

    public function name(): string
    {
        return 'project_profitability';
    }

    public function description(): string
    {
        return 'Summarize project profitability: number of projects per status, total contract value, budget, '
            . 'actual labor and direct cost, recognized revenue, gross margin and overall margin percent. Optional '
            . 'filters: status, branch and a date range for the cost and revenue figures. '
            . 'Returns aggregates only, never project names, customer names or employee identities.';
    }

    public function permissionsAny(): array
    {
        return ['project_profitability_report'];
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
                'status' => [
                    'type' => 'string',
                    'enum' => Project::STATUSES,
                    'description' => 'Project status filter. Omit to include every status.',
                ],
                'date_from' => [
                    'type' => 'string',
                    'description' => 'Start date (YYYY-MM-DD) for cost and revenue figures. Omit for all time.',
                ],
                'date_to' => [
                    'type' => 'string',
                    'description' => 'End date (YYYY-MM-DD) for cost and revenue figures. Omit for all time.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->validateArguments($args);

        // Fail-closed lintas perusahaan: hanya cabang di perusahaan user (lalu default). allowedBranchIds() tetap menolak perusahaan di luar akses user.
        $companyId = $this->activeCompanyId($user);
        $branchId = app(BranchScopeResolver::class)->resolve(
            $user,
            isset($args['branch_id']) ? (int) $args['branch_id'] : null,
            strict: true,
            companyId: $companyId,
        );
        $allowedBranchIds = $companyId !== null ? app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId) : [];
        $status = isset($args['status']) ? (string) $args['status'] : null;
        $from = filled($args['date_from'] ?? null) ? (string) $args['date_from'] : null;
        $to = filled($args['date_to'] ?? null) ? (string) $args['date_to'] : null;

        $byStatus = [];
        $metrics = (function () use (&$byStatus, $status, $branchId, $allowedBranchIds, $from, $to, $companyId): iterable {
            $filters = $status !== null ? ['status' => $status] : [];

            foreach ($this->report->allMetrics($filters, $branchId !== null ? [$branchId] : $allowedBranchIds, $from, $to, $companyId) as $row) {
                $key = (string) $row['status'];
                $byStatus[$key] = ($byStatus[$key] ?? 0) + 1;

                yield $row;
            }
        })();
        $totals = $this->profitability->totals($metrics);

        ksort($byStatus);

        $data = [
            'branch_id' => $branchId,
            'filters' => ['status' => $status, 'date_from' => $from, 'date_to' => $to],
            'by_status' => array_map(
                fn (string $key): array => ['status' => $key, 'project_count' => $byStatus[$key]],
                array_keys($byStatus),
            ),
            'totals' => $totals,
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: count($byStatus),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    private function activeCompanyId(User $user): ?int
    {
        // Murni dari $user (tanpa request() global): tool juga berjalan di queue worker yang singleton request-nya bisa tercemar.
        $resolver = app(CompanyScopeResolver::class);

        return $resolver->userCompanyId($user) ?? $resolver->defaultCompanyId();
    }

    /**
     * ToolRegistry hanya mengecek tipe dasar; enum, format tanggal, dan urutan tanggal divalidasi di sini agar tidak 500.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException
     */
    private function validateArguments(array $args): void
    {
        $this->assertPositiveBranchId($args);

        $validator = Validator::make($args, [
            'status' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(Project::STATUSES)],
            'date_from' => ['bail', 'sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['bail', 'sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        ProjectRuleSet::assertOrdered(
            filled($args['date_from'] ?? null) ? (string) $args['date_from'] : null,
            filled($args['date_to'] ?? null) ? (string) $args['date_to'] : null,
            'date_to',
        );
    }
}
