<?php

namespace App\Services\Assistant\Tools;

use App\Actions\AgingDashboard\GetAgingDashboardDataAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\Currency\MixedCurrencyException;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Support\Carbon;

/**
 * Basis tool ringkasan aging AR/AP. Hanya memproyeksikan ringkasan agregat dan
 * maks ~5 pelanggan/pemasok teratas tanpa catatan bebas.
 *
 * Mata uang campuran (guardHomogeneousCurrency di action) ditangkap dan
 * dikembalikan sebagai status 'mixed_currency' terstruktur, bukan exception.
 */
abstract class AbstractAgingSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const TOP_PARTNER_LIMIT = 5;

    public function permissionsAny(): array
    {
        return ['aging_dashboard'];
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
                    'description' => 'As-of date (YYYY-MM-DD). Defaults to today.',
                ],
                'branch_id' => [
                    'type' => 'integer',
                    'description' => 'Branch ID. Must be within the user\'s allowed branches.',
                ],
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $asOf = $this->resolveAsOfDate($args['as_of_date'] ?? null);

        try {
            $data = app(GetAgingDashboardDataAction::class)->execute($asOf, $branchId, 'original', $this->companyIdFor($user));
        } catch (MixedCurrencyException $e) {
            return $this->mixedCurrencyResult($args, $asOf, $branchId, $e);
        }

        $summary = $data[$this->side() . '_summary'];
        $partners = array_slice($data[$this->topPartnersKey()], 0, self::TOP_PARTNER_LIMIT);

        $payload = [
            'status' => 'ok',
            'as_of_date' => $asOf,
            'branch_id' => $branchId,
            'summary' => $this->projectSummary($summary),
            'buckets' => $this->projectBuckets($data[$this->side() . '_buckets']),
            'top_partners' => array_map(fn (array $row): array => $this->projectPartner($row), $partners),
        ];

        return new ToolInvocationResult(
            data: $payload,
            rowCount: count($partners),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /** 'ar' | 'ap' */
    abstract protected function side(): string;

    /** 'customer' | 'supplier' */
    abstract protected function partnerKey(): string;

    /**
     * Murni dari $user (tanpa request() global): tool juga berjalan di queue worker.
     */
    private function companyIdFor(User $user): ?int
    {
        $resolver = app(CompanyScopeResolver::class);

        return $resolver->userCompanyId($user) ?? $resolver->defaultCompanyId();
    }

    private function mixedCurrencyResult(array $args, string $asOf, ?int $branchId, MixedCurrencyException $e): ToolInvocationResult
    {
        $payload = [
            'status' => 'mixed_currency',
            'as_of_date' => $asOf,
            'branch_id' => $branchId,
            'currencies' => array_map(
                static fn (string $code): string => ToolInvocationResult::truncateUntrustedText($code, 16),
                $e->currencies,
            ),
            'message' => 'Outstanding documents use more than one currency. '
                . 'Open the aging report to review each currency separately.',
        ];

        return new ToolInvocationResult(
            data: $payload,
            rowCount: 0,
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    private function topPartnersKey(): string
    {
        return $this->partnerKey() === 'customer' ? 'top_overdue_customers' : 'top_overdue_suppliers';
    }

    private function resolveAsOfDate(mixed $input): string
    {
        if (! is_string($input) || $input === '') {
            return Carbon::today()->toDateString();
        }

        if (! Carbon::canBeCreatedFromFormat($input, 'Y-m-d')) {
            return Carbon::today()->toDateString();
        }

        return Carbon::createFromFormat('Y-m-d', $input)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function projectSummary(array $summary): array
    {
        return [
            'total_outstanding' => (float) $summary['total_outstanding'],
            'current' => (float) $summary['current'],
            'days_1_30' => (float) $summary['1_30'],
            'days_31_60' => (float) $summary['31_60'],
            'days_61_90' => (float) $summary['61_90'],
            'days_over_90' => (float) $summary['over_90'],
            'overdue_amount' => (float) $summary['overdue_amount'],
            'overdue_percentage' => (float) $summary['overdue_percentage'],
            'document_count' => (int) $summary['invoice_count'],
            'overdue_document_count' => (int) $summary['overdue_count'],
        ];
    }

    /**
     * @param  array<int, array{label: string, amount: float, percentage: float}>  $buckets
     * @return list<array{label: string, amount: float, percentage: float}>
     */
    private function projectBuckets(array $buckets): array
    {
        return array_values(array_map(
            static fn (array $b): array => [
                'label' => ToolInvocationResult::truncateUntrustedText($b['label'], 32),
                'amount' => (float) $b['amount'],
                'percentage' => (float) $b['percentage'],
            ],
            $buckets,
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function projectPartner(array $row): array
    {
        $id = $this->partnerKey() . '_id';
        $name = $this->partnerKey() . '_name';
        $count = $this->side() === 'ar' ? 'invoice_count' : 'bill_count';

        return [
            'id' => (int) $row[$id],
            'name' => ToolInvocationResult::truncateUntrustedText((string) $row[$name]),
            'outstanding_amount' => (float) $row['outstanding_amount'],
            'overdue_amount' => (float) $row['overdue_amount'],
            'document_count' => (int) $row[$count],
            'oldest_due_date' => $row['oldest_due_date'],
            'max_days_overdue' => (int) $row['max_days_overdue'],
        ];
    }
}
