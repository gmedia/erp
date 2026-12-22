<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: kesiapan tutup buku bulanan (read-only, agregat murni; v3.5.0, #1888).
 *
 * Selalu terkunci pada perusahaan aktif user (fail-closed bila perusahaan tidak dapat di-resolve) dan
 * cabang yang diizinkan (`BranchScopeResolver`). Jumlah jurnal draft/posted dibatasi ke perusahaan
 * dan cabang dalam cakupan; baris `period_closings` dibatasi ke perusahaan yang sama. Tidak pernah
 * menulis data, memanggil LLM, atau memproyeksikan identitas/nomor dokumen.
 */
final class MonthEndCloseReadinessTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public const PERMISSIONS = [
        'period_closing',
        'journal_entry',
        'business_health_check.view',
    ];

    public function name(): string
    {
        return 'month_end_close_readiness';
    }

    public function description(): string
    {
        return 'Read-only month-end close readiness check for one accounting period (YYYY-MM, defaults to the previous '
            . 'calendar month): matching fiscal year status, closed/open/reopened period closings, draft and posted '
            . 'journal entry counts within the active company and authorized branches, a ready_to_close flag, and '
            . 'localized blockers. Returns aggregates only, never personal data or document details.';
    }

    /**
     * @return list<string>
     */
    public function permissionsAny(): array
    {
        return self::PERMISSIONS;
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
                'period' => [
                    'type' => 'string',
                    'description' => 'Target accounting period in YYYY-MM format. Defaults to the previous calendar month.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->assertPositiveBranchId($args);
        $period = $this->resolvePeriod($args);

        $companyId = $this->assistantCompanyId($user);

        if ($companyId === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $requestedBranchId = isset($args['branch_id']) ? (int) $args['branch_id'] : null;
        $branchId = $this->resolveStrictBranch($user, $requestedBranchId);

        $start = Carbon::createFromFormat('Y-m-d', $period . '-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $year = (int) $start->year;
        $month = (int) $start->month;

        $fiscalYear = $this->matchingFiscalYear($start->toDateString(), $end->toDateString());
        $closings = $this->periodClosings($companyId, $year, $month, $fiscalYear);
        $counts = $this->journalCounts($user, $companyId, $branchId, $start->toDateString(), $end->toDateString());

        $closedCount = $closings->filter(fn (PeriodClosing $row): bool => $row->status === 'closed')->count();
        $reopenedCount = $closings->filter(fn (PeriodClosing $row): bool => $row->status === 'reopened')->count();
        $draftClosingCount = $closings->filter(fn (PeriodClosing $row): bool => $row->status === 'draft')->count();
        $openCount = $closings->count() - $closedCount;
        $isClosed = $closedCount > 0 && $openCount === 0;
        $closingStatus = $isClosed ? 'closed' : ($reopenedCount > 0 ? 'reopened' : 'open');

        $closingRows = $closings
            ->take(ToolInvocationResult::MAX_ROWS)
            ->map(fn (PeriodClosing $row): array => [
                'book_code' => (string) $row->book_code,
                'closing_type' => (string) $row->closing_type,
                'status' => (string) $row->status,
                'closed_at' => $row->closed_at?->toIso8601String(),
                'reopened_at' => $row->reopened_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $draftCount = $counts['draft'];
        $postedCount = $counts['posted'];
        $blockers = $this->blockers($period, $fiscalYear, $draftCount, $isClosed);

        $data = [
            'period' => $period,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'branch_id' => $branchId,
            'fiscal_year' => $fiscalYear === null ? null : [
                'name' => (string) $fiscalYear->name,
                'status' => (string) $fiscalYear->status,
                'start_date' => $fiscalYear->start_date->toDateString(),
                'end_date' => $fiscalYear->end_date->toDateString(),
                'is_open' => $fiscalYear->status === 'open',
            ],
            'period_closings' => [
                'status' => $closingStatus,
                'is_closed' => $isClosed,
                'closed_count' => $closedCount,
                'open_count' => $openCount,
                'draft_count' => $draftClosingCount,
                'reopened_count' => $reopenedCount,
                'has_open_rows' => $openCount > 0,
                'has_reopened_rows' => $reopenedCount > 0,
                'rows' => $closingRows,
            ],
            'draft_journal_entries' => $draftCount,
            'posted_journal_entries' => $postedCount,
            'journal_entries' => [
                'draft' => $draftCount,
                'posted' => $postedCount,
            ],
            'ready_to_close' => $blockers === [],
            'blockers' => $blockers,
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: count($closingRows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException
     */
    private function resolvePeriod(array $args): string
    {
        $raw = $args['period'] ?? null;

        if (is_string($raw)) {
            $raw = trim($raw);

            if ($raw === '') {
                $raw = null;
            }
        }

        $validator = Validator::make(['period' => $raw], [
            'period' => ['bail', 'nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ], [
            'period.regex' => (string) __('assistant.month_end_close.invalid_period'),
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        if ($raw === null) {
            return now()->startOfMonth()->subMonth()->format('Y-m');
        }

        $period = (string) $raw;
        $year = (int) substr($period, 0, 4);

        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages([
                'period' => [(string) __('assistant.month_end_close.invalid_period')],
            ]);
        }

        return $period;
    }

    private function matchingFiscalYear(string $periodStart, string $periodEnd): ?FiscalYear
    {
        return FiscalYear::query()
            ->where('start_date', '<=', $periodEnd)
            ->where('end_date', '>=', $periodStart)
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, PeriodClosing>
     */
    private function periodClosings(int $companyId, int $year, int $month, ?FiscalYear $fiscalYear): Collection
    {
        $query = PeriodClosing::query()
            ->where(function ($q) use ($year, $month, $fiscalYear): void {
                $q->where(function ($monthly) use ($year, $month): void {
                    $monthly->where('closing_type', 'monthly')
                        ->where('period_year', $year)
                        ->where('period_month', $month);
                });

                if ($fiscalYear !== null) {
                    $q->orWhere(function ($annual) use ($fiscalYear): void {
                        $annual->where('closing_type', 'annual')
                            ->where('fiscal_year_id', $fiscalYear->id);
                    });
                } else {
                    $q->orWhere(function ($annual) use ($year): void {
                        $annual->where('closing_type', 'annual')
                            ->where('period_year', $year)
                            ->whereNull('period_month');
                    });
                }
            })
            ->orderBy('book_code')
            ->orderBy('closing_type')
            ->orderBy('id');

        CompanyQueryScope::applyColumn($query, 'period_closings.company_id', $companyId);

        return $query->get([
            'id',
            'book_code',
            'closing_type',
            'period_month',
            'period_year',
            'status',
            'closed_at',
            'reopened_at',
        ]);
    }

    /**
     * @return array{draft: int, posted: int}
     */
    private function journalCounts(User $user, int $companyId, ?int $branchId, string $periodStart, string $periodEnd): array
    {
        $query = JournalEntry::query()
            ->whereBetween('entry_date', [$periodStart, $periodEnd])
            ->whereIn('status', ['draft', 'posted']);

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } else {
            $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId);

            $query->where(function ($inner) use ($allowedBranchIds): void {
                $inner->whereIn('branch_id', $allowedBranchIds)->orWhereNull('branch_id');
            });
        }

        $rows = $query
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'draft' => (int) ($rows['draft'] ?? 0),
            'posted' => (int) ($rows['posted'] ?? 0),
        ];
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function blockers(string $period, ?FiscalYear $fiscalYear, int $draftCount, bool $isClosed): array
    {
        $blockers = [];

        if ($fiscalYear === null) {
            $blockers[] = [
                'code' => 'fiscal_year_missing',
                'message' => (string) __('assistant.month_end_close.blockers.fiscal_year_missing', ['period' => $period]),
            ];
        } elseif ($fiscalYear->status !== 'open') {
            $blockers[] = [
                'code' => 'fiscal_year_not_open',
                'message' => (string) __('assistant.month_end_close.blockers.fiscal_year_not_open', ['status' => $fiscalYear->status]),
            ];
        }

        if ($draftCount > 0) {
            $blockers[] = [
                'code' => 'draft_journal_entries',
                'message' => (string) __('assistant.month_end_close.blockers.draft_journal_entries', ['count' => $draftCount]),
            ];
        }

        if ($isClosed) {
            $blockers[] = [
                'code' => 'period_already_closed',
                'message' => (string) __('assistant.month_end_close.blockers.period_already_closed', ['period' => $period]),
            ];
        }

        return $blockers;
    }
}
