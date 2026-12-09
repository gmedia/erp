<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan kepatuhan pajak (agregat murni, read-only).
 *
 * Mengembalikan jumlah dan total PPN keluaran/masukan per status, serta bukti
 * potong PPh per jenis pajak dan status untuk satu periode. TIDAK pernah
 * memproyeksikan identitas lawan transaksi (NIK, NPWP, nama, alamat): UU PDP.
 *
 * Tidak ada tabel periode pajak terpisah; status periode diturunkan dari dokumen.
 */
final class TaxComplianceSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public function name(): string
    {
        return 'tax_compliance_summary';
    }

    public function description(): string
    {
        return 'Summarize tax compliance for one tax period: count and total DPP/PPN of tax invoices (output and '
            . 'input VAT) grouped by status, and withholding tax slips (PPh) grouped by tax type and status. Returns '
            . 'aggregates only, never taxpayer identities.';
    }

    public function permissionsAny(): array
    {
        return ['tax_report'];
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
                'period_year' => [
                    'type' => 'integer',
                    'minimum' => 2000,
                    'maximum' => 2100,
                    'description' => 'Tax period year. Defaults to the current year.',
                ],
                'period_month' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 12,
                    'description' => 'Tax period month (1-12). Omit to summarize the whole year.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->validatePeriodArguments($args);

        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $year = isset($args['period_year']) ? (int) $args['period_year'] : (int) now()->year;
        $month = isset($args['period_month']) ? (int) $args['period_month'] : null;

        $vatRows = $this->applyPeriod(DB::table('tax_invoices'), 'tax_invoices', $branchId, $year, $month, $user)
            ->select(['tax_invoices.direction', 'tax_invoices.status'])
            ->selectRaw(
                'COUNT(*) as document_count, COALESCE(SUM(tax_invoices.dpp_idr), 0) as dpp_total, '
                . 'COALESCE(SUM(tax_invoices.ppn_idr), 0) as ppn_total',
            )
            ->groupBy('tax_invoices.direction', 'tax_invoices.status')
            ->orderBy('tax_invoices.direction')
            ->orderBy('tax_invoices.status')
            ->get();

        $withholdingRows = $this->applyPeriod(DB::table('withholding_tax_slips'), 'withholding_tax_slips', $branchId, $year, $month, $user)
            ->join('tax_rules', 'tax_rules.id', '=', 'withholding_tax_slips.tax_rule_id')
            ->select(['tax_rules.tax_type', 'withholding_tax_slips.direction', 'withholding_tax_slips.status'])
            ->selectRaw(
                'COUNT(*) as slip_count, COALESCE(SUM(withholding_tax_slips.dpp_amount), 0) as dpp_total, '
                . 'COALESCE(SUM(withholding_tax_slips.withholding_amount_idr), 0) as withholding_total',
            )
            ->groupBy('tax_rules.tax_type', 'withholding_tax_slips.direction', 'withholding_tax_slips.status')
            ->orderBy('tax_rules.tax_type')
            ->orderBy('withholding_tax_slips.direction')
            ->orderBy('withholding_tax_slips.status')
            ->get();

        $data = [
            'period' => ['year' => $year, 'month' => $month],
            'branch_id' => $branchId,
            'tax_invoices' => $vatRows->map(fn (object $row): array => [
                'direction' => (string) $row->direction,
                'status' => (string) $row->status,
                'document_count' => (int) $row->document_count,
                'dpp_total' => $this->formatMoney($row->dpp_total),
                'ppn_total' => $this->formatMoney($row->ppn_total),
            ])->values()->all(),
            'withholding_tax_slips' => $withholdingRows->map(fn (object $row): array => [
                'tax_type' => (string) $row->tax_type,
                'direction' => (string) $row->direction,
                'status' => (string) $row->status,
                'slip_count' => (int) $row->slip_count,
                'dpp_total' => $this->formatMoney($row->dpp_total),
                'withholding_total' => $this->formatMoney($row->withholding_total),
            ])->values()->all(),
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: $vatRows->count() + $withholdingRows->count(),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Validasi rentang periode dan branch_id. ToolRegistry hanya mengecek tipe, bukan minimum/maximum.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila periode di luar rentang atau branch_id tidak positif
     */
    private function validatePeriodArguments(array $args): void
    {
        $this->assertPositiveBranchId($args);

        $validator = Validator::make($args, [
            'period_year' => ['sometimes', 'nullable', 'integer', 'between:2000,2100'],
            'period_month' => ['sometimes', 'nullable', 'integer', 'between:1,12'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    /**
     * Batasi ke cabang (bila ada), tahun, dan bulan (bila diminta). Kolom diqualifikasi
     * dengan nama tabel agar aman bila kelak di-join.
     */
    private function applyPeriod(Builder $query, string $table, ?int $branchId, int $year, ?int $month, User $user): Builder
    {
        $this->scopeToUserCompany($query, $user, $table . '.company_id');

        return $query
            ->when($branchId !== null, fn (Builder $q) => $q->where($table . '.branch_id', $branchId))
            ->where($table . '.tax_period_year', $year)
            ->when($month !== null, fn (Builder $q) => $q->where($table . '.tax_period_month', $month));
    }
}
