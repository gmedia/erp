<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Basis bersama tool outstanding F1 (AR customer dan AP supplier).
 *
 * Tool hanya membaca ringkasan agregat per partner. Tidak memakai FormRequest
 * laporan (ForcesBranchScopeOnReportRequest membaca Auth::user()) dan tidak
 * memakai Auth::*. Scope cabang ditegakkan lewat BranchScopeResolver mode
 * strict dengan $user eksplisit.
 *
 * Mata uang campuran TIDAK melempar exception: hasil dikelompokkan per
 * (partner, currency) sehingga respons tetap valid untuk model.
 */
abstract class AbstractOutstandingTool extends AbstractAssistantTool
{
    public const DEFAULT_LIMIT = 10;

    public const MAX_LIMIT = 50;

    public function __construct(protected readonly BranchScopeResolver $branchScope) {}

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
        $branchId = $this->branchScope->resolve(
            $user,
            isset($args['branch_id']) ? (int) $args['branch_id'] : null,
            strict: true,
        );

        $limit = $this->resolveRowLimit($args);
        $search = trim((string) ($args['search'] ?? ''));

        $partners = [];

        foreach ($this->aggregateByPartner($branchId, $search, $limit) as $row) {
            $partners[] = [
                'partner_id' => (int) $row->partner_id,
                'partner_name' => ToolInvocationResult::truncateUntrustedText((string) $row->partner_name),
                $this->countKey() => (int) $row->document_count,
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

    /** Tabel dokumen piutang/utang (customer_invoices / supplier_bills). */
    abstract protected function documentTable(): string;

    /** Kolom FK partner pada tabel dokumen (customer_id / supplier_id). */
    abstract protected function partnerForeignKey(): string;

    /** Tabel partner (customers / suppliers). */
    abstract protected function partnerTable(): string;

    /** Status dokumen yang masih outstanding. */
    abstract protected function outstandingStatuses(): array;

    /** Kunci jumlah dokumen pada payload ('invoice_count' / 'bill_count'). */
    abstract protected function countKey(): string;

    /**
     * @return list<object>
     */
    private function aggregateByPartner(?int $branchId, string $search, int $limit): array
    {
        $fk = $this->partnerForeignKey();

        $query = DB::table($this->documentTable() . ' as d')
            ->join($this->partnerTable() . ' as p', 'd.' . $fk, '=', 'p.id')
            ->whereIn('d.status', $this->outstandingStatuses())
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
            ->limit($limit);

        return $query->get()->all();
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function resolveRowLimit(array $args): int
    {
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;

        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw ValidationException::withMessages([
                'limit' => ['Argumen limit harus di antara 1 dan ' . self::MAX_LIMIT . '.'],
            ]);
        }

        return $limit;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
