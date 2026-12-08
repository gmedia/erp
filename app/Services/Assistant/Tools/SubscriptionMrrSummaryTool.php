<?php

namespace App\Services\Assistant\Tools;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use App\Services\Subscriptions\SubscriptionMrrCalculator;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan MRR/ARR langganan (agregat murni, read-only, T4A-PR4 #1112).
 *
 * Mengembalikan MRR/ARR per mata uang, jumlah langganan per status, tingkat churn, dan total tagihan bermasalah
 * (gagal / menunggu / jatuh tempo) per mata uang. TIDAK pernah memproyeksikan identitas pelanggan (nama, email,
 * telepon, NPWP, nomor langganan): UU PDP. Seluruh nominal dihitung BCMath oleh {@see SubscriptionMrrCalculator}.
 */
final class SubscriptionMrrSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public function __construct(private readonly SubscriptionMrrCalculator $calculator) {}

    public function name(): string
    {
        return 'subscription_mrr_summary';
    }

    public function description(): string
    {
        return 'Summarize recurring subscription revenue: MRR and ARR per currency, subscription counts by status '
            . '(active, trial, paused, cancelled, ...), churn rate over the last 30 days, and unpaid billing totals '
            . 'grouped by currency and status (failed, pending, overdue). Returns aggregates only, never customer identities.';
    }

    public function permissionsAny(): array
    {
        return ['subscription'];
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
                'as_of_date' => [
                    'type' => 'string',
                    'description' => 'Reference date in YYYY-MM-DD for the churn window. Defaults to today.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->validateArguments($args);

        // Perusahaan dikunci ke perusahaan milik user, tanpa menyentuh singleton global `request()` (aman untuk
        // queue worker / Octane: tidak ada pencemaran lintas tenant). Cabang wajib milik perusahaan itu (403 bila tidak).
        $companies = app(CompanyScopeResolver::class);
        $companyId = $companies->userCompanyId($user) ?? $companies->defaultCompanyId();
        $branchId = app(BranchScopeResolver::class)->resolve(
            $user,
            isset($args['branch_id']) ? (int) $args['branch_id'] : null,
            strict: true,
            companyId: $companyId,
        );
        $asOf = filled($args['as_of_date'] ?? null) ? (string) $args['as_of_date'] : now()->toDateString();

        $data = $this->calculator->summarize($asOf, $branchId, $companyId);

        return new ToolInvocationResult(
            data: $data,
            rowCount: count($data['recurring']) + count($data['billing']),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * ToolRegistry hanya mengecek tipe; format tanggal dan branch_id positif divalidasi di sini.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila tanggal bukan Y-m-d atau branch_id tidak positif
     */
    private function validateArguments(array $args): void
    {
        $this->assertPositiveBranchId($args);

        $validator = Validator::make($args, [
            'as_of_date' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }
}
