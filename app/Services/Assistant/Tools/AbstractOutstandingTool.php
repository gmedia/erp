<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Basis bersama tool outstanding F1 (AR customer dan AP supplier).
 *
 * Tool hanya membaca ringkasan agregat per partner. Tidak memakai FormRequest
 * laporan (ForcesBranchScopeOnReportRequest membaca Auth::user()) dan tidak
 * memakai Auth::*. Scope cabang ditegakkan lewat ResolvesAssistantBranchScope
 * (mode strict dengan $user eksplisit).
 *
 * Mata uang campuran TIDAK melempar exception: hasil dikelompokkan per
 * (partner, currency) sehingga respons tetap valid untuk model.
 *
 * Subclass cukup mendeklarasikan nama, deskripsi, izin, dan pemetaan tabel/status.
 */
abstract class AbstractOutstandingTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 50;

    public function scopeMode(): string
    {
        return 'branch';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'branch_id' => [
                    'type' => 'integer',
                    'description' => 'Optional branch ID. Users without view_all_branches may only use their own branch.',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional partner name search (max 255 characters).',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'description' => 'Maximum partner rows to return (1-50, default 10).',
                ],
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $limit = $this->resolveLimit($args, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $search = trim((string) ($args['search'] ?? ''));

        $partners = [];

        foreach ($this->aggregateByPartner($branchId, $search, $limit, $user) as $row) {
            $partners[] = [
                'partner_id' => (int) $row->partner_id,
                'partner_name' => ToolInvocationResult::truncateUntrustedText((string) $row->partner_name),
                $this->source()['count_key'] => (int) $row->document_count,
                'total_outstanding' => number_format((float) $row->total_outstanding, 2, '.', ''),
                'overdue_amount' => number_format((float) $row->overdue_amount, 2, '.', ''),
                'currency' => (string) $row->currency,
            ];
        }

        return new ToolInvocationResult(
            data: ['partners' => $partners, 'branch_id' => $branchId],
            rowCount: count($partners),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Pemetaan sumber data satu sisi (AR atau AP).
     *
     * - document_table: customer_invoices | supplier_bills
     * - partner_key:    customer_id | supplier_id (FK partner di tabel dokumen)
     * - partner_table:  customers | suppliers
     * - statuses:       status dokumen yang masih outstanding
     * - count_key:      invoice_count | bill_count (kunci jumlah dokumen di payload)
     *
     * @return array{document_table: string, partner_key: string, partner_table: string, statuses: list<string>, count_key: string}
     */
    abstract protected function source(): array;

    /**
     * @return list<object>
     */
    private function aggregateByPartner(?int $branchId, string $search, int $limit, User $user): array
    {
        $source = $this->source();

        return DB::table($source['document_table'] . ' as d')
            ->join($source['partner_table'] . ' as p', 'd.' . $source['partner_key'], '=', 'p.id')
            ->tap(fn (Builder $q) => $this->scopeToUserCompany($q, $user, 'd.company_id'))
            ->whereIn('d.status', $source['statuses'])
            ->where('d.amount_due', '>', 0)
            ->when($branchId !== null, fn (Builder $q) => $q->where('d.branch_id', $branchId))
            ->when($search !== '', fn (Builder $q) => $q->where('p.name', 'like', '%' . $this->escapeLike($search) . '%'))
            ->selectRaw(
                'p.id as partner_id, p.name as partner_name, d.currency as currency, '
                . 'COUNT(*) as document_count, '
                . 'COALESCE(SUM(d.amount_due), 0) as total_outstanding, '
                . 'COALESCE(SUM(CASE WHEN d.due_date < ? THEN d.amount_due ELSE 0 END), 0) as overdue_amount',
                [now()->toDateString()],
            )
            ->groupBy('p.id', 'p.name', 'd.currency')
            ->orderByDesc('total_outstanding')
            ->orderBy('p.id')
            ->limit($limit)
            ->get()
            ->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
