<?php

namespace App\Services\ItgcAudit;

use App\Health\SystemHealthRunner;
use App\Models\AccountingBook;
use App\Models\ApprovalFlow;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Support\Accounting\BookQueryScope;
use App\Support\ExportStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Health\Checks\Result;
use Throwable;
use ZipArchive;

/**
 * Generator paket bukti audit ITGC 5-kontrol Big-4 KAP (T9C-PR5, #1686).
 *
 * Seluruh evaluasi dibatasi ketat pada `$companyId` (tanpa kebocoran data
 * perusahaan lain), tidak pernah memuat hash password/token/2FA atau nomor
 * identitas/telepon mentah, dan menyanitasi setiap sel CSV melalui
 * SpreadsheetArchiveGuard::sanitizeCellString().
 */
class ItgcAuditPackageGenerator
{
    /**
     * Status employment yang menandakan hubungan kerja sudah berakhir.
     *
     * @var list<string>
     */
    private const TERMINATED_STATUSES = [
        'terminated',
        'resigned',
        'inactive',
        'dismissed',
        'retired',
    ];

    private const JOURNAL_CHUNK_SIZE = 500;

    private const ACTIVITY_ID_CHUNK_SIZE = 1000;

    /**
     * Matriks aturan SoD faktual (kode aturan => [nama, sisi kiri, sisi kanan]).
     *
     * @var array<string, array{name: string, left: list<string>, right: list<string>}>
     */
    private const SOD_RULES = [
        'SOD-P2P-01' => [
            'name' => 'Vendor master maintenance conflicts with AP payment/disbursement approval',
            'left' => ['supplier.create', 'supplier.edit'],
            'right' => ['ap_payment.create', 'ap_payment.edit', 'ap_disbursement_batches.approve'],
        ],
        'SOD-P2P-02' => [
            'name' => 'Supplier bill variance approval conflicts with purchasing, receiving, or bill creation',
            'left' => ['supplier_bill.approve_match_variance'],
            'right' => ['purchase_order.create', 'goods_receipt.create', 'supplier_bill.create'],
        ],
        'SOD-R2R-01' => [
            'name' => 'Journal entry creation conflicts with period closing or posting journal edits',
            'left' => ['journal_entry.create', 'journal_entry.edit'],
            'right' => ['period_closing.edit', 'posting_journal.edit'],
        ],
        'SOD-O2C-01' => [
            'name' => 'Credit limit override conflicts with sales order or AR receipt creation',
            'left' => ['sales_order.override_credit'],
            'right' => ['sales_order.create', 'ar_receipt.create'],
        ],
        'SOD-MFG-01' => [
            'name' => 'Production order creation conflicts with production order release',
            'left' => ['production_order.create'],
            'right' => ['production_order.release'],
        ],
    ];

    /**
     * Izin efektif yang melekat pada keanggotaan approver ApprovalFlowStep
     * berdasarkan tipe dokumen yang disetujui.
     *
     * @var array<string, list<string>>
     */
    private const APPROVAL_PERMISSION_MAP = [
        'SupplierBill' => ['supplier_bill.approve_match_variance'],
        'SupplierBillItem' => ['supplier_bill.approve_match_variance'],
        'ApDisbursementBatch' => ['ap_disbursement_batches.approve'],
        'ApPayment' => ['ap_disbursement_batches.approve'],
    ];

    /**
     * @var array<string, array{name: string, file: string}>
     */
    private const CONTROLS = [
        'AC-01' => [
            'name' => 'User Access & Terminated Employee Session Control',
            'file' => 'ac-01-access-matrix.csv',
        ],
        'AC-02' => [
            'name' => 'Segregation of Duties (SoD) Conflict Matrix',
            'file' => 'ac-02-sod-conflicts.csv',
        ],
        'CM-01' => [
            'name' => 'Multi-Book Journal Balance, Immutability & Sequence Gap Proof',
            'file' => 'cm-01-journal-integrity.json',
        ],
        'OP-01' => [
            'name' => 'Period Lock & Cut-Off Integrity',
            'file' => 'op-01-period-cutoff.json',
        ],
        'BC-01' => [
            'name' => 'Security Audit Trail & System Health Snapshot',
            'file' => 'bc-01-security-health.json',
        ],
    ];

    public function __construct(private readonly SystemHealthRunner $healthRunner) {}

    public function generate(
        int $companyId,
        FiscalYear $fiscalYear,
        string $periodStart,
        string $periodEnd,
        ?int $generatedBy = null,
    ): ItgcAuditPackage {
        $start = Carbon::parse($periodStart)->startOfDay();
        $end = Carbon::parse($periodEnd)->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'period_end' => [__('itgc_audit.period_end_before_start')],
            ]);
        }

        $periodStartDate = $start->toDateString();
        $periodEndDate = $end->toDateString();
        $generatedAt = now();
        $packageCode = sprintf(
            'ITGC-%s-%s-%s',
            $start->format('Ymd'),
            $end->format('Ymd'),
            Str::upper(Str::random(8)),
        );
        $diskName = ExportStorage::privateDiskName();
        $archivePath = sprintf('itgc-audit/%d/%s.zip', $companyId, $packageCode);

        $package = ItgcAuditPackage::query()->create([
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => $periodStartDate,
            'period_end' => $periodEndDate,
            'package_code' => $packageCode,
            'status' => ItgcAuditPackage::STATUS_GENERATING,
            'controls_summary_json' => [],
            'manifest_sha256' => str_repeat('0', 64),
            'archive_disk' => $diskName,
            'archive_path' => $archivePath,
            'archive_size_bytes' => 0,
            'generated_by' => $generatedBy,
            'generated_at' => $generatedAt,
        ]);

        try {
            $employees = $this->companyEmployees($companyId);
            $approvalMemberships = $this->approvalMemberships($employees);

            $controlResults = [
                'AC-01' => $this->evaluateAccessMatrix($employees),
                'AC-02' => $this->evaluateSodMatrix($employees, $approvalMemberships),
                'CM-01' => $this->evaluateJournalIntegrity($companyId, $fiscalYear, $periodStartDate, $periodEndDate),
                'OP-01' => $this->evaluatePeriodCutoff($companyId, $fiscalYear, $periodStartDate, $periodEndDate),
                'BC-01' => $this->evaluateSecurityAndHealth($companyId, $periodStartDate, $periodEndDate),
            ];

            $files = [];
            $controlsSummary = [];
            $passCount = 0;
            $warningCount = 0;

            foreach (self::CONTROLS as $code => $meta) {
                $result = $controlResults[$code];
                $files[$meta['file']] = $result['content'];
                $controlsSummary[$code] = [
                    'name' => $meta['name'],
                    'status' => $result['status'],
                    'findings_count' => $result['findings_count'],
                ];

                if ($result['status'] === 'pass') {
                    $passCount++;
                } else {
                    $warningCount++;
                }
            }

            $manifestFiles = [];
            foreach ($files as $name => $content) {
                $manifestFiles[] = [
                    'name' => $name,
                    'size_bytes' => strlen($content),
                    'sha256' => hash('sha256', $content),
                ];
            }

            $manifest = [
                'package_code' => $packageCode,
                'company_id' => $companyId,
                'fiscal_year_id' => $fiscalYear->id,
                'period_start' => $periodStartDate,
                'period_end' => $periodEndDate,
                'generated_at' => $generatedAt->toIso8601String(),
                'controls' => $controlsSummary,
                'summary' => [
                    'pass' => $passCount,
                    'warning' => $warningCount,
                ],
                'files' => $manifestFiles,
            ];

            $manifestJson = $this->canonicalJson($manifest);
            $files['manifest.json'] = $manifestJson;
            $zipBytes = $this->buildZip($files);

            Storage::disk($diskName)->put($archivePath, $zipBytes);

            $package->update([
                'status' => ItgcAuditPackage::STATUS_COMPLETED,
                'controls_summary_json' => $controlsSummary + [
                    'summary' => ['pass' => $passCount, 'warning' => $warningCount],
                ],
                'manifest_sha256' => hash('sha256', $manifestJson),
                'archive_size_bytes' => strlen($zipBytes),
            ]);
        } catch (Throwable $exception) {
            $package->update(['status' => ItgcAuditPackage::STATUS_FAILED]);

            throw $exception;
        }

        return $package->refresh();
    }

    /**
     * Karyawan yang memiliki employment di perusahaan aktif (berdasarkan
     * `branches.company_id = $companyId`, atau employment tanpa cabang dengan
     * `company_id = $companyId`).
     *
     * @return Collection<int, Employee>
     */
    private function companyEmployees(int $companyId): Collection
    {
        $employmentScope = function (Builder|HasMany $query) use ($companyId): void {
            $query->where(function (Builder $inner) use ($companyId): void {
                $inner->whereHas('branch', fn (Builder $branch) => $branch->where('company_id', $companyId))
                    ->orWhere(function (Builder $noBranch) use ($companyId): void {
                        $noBranch->whereNull('branch_id')->where('company_id', $companyId);
                    });
            });
        };

        return Employee::query()
            ->whereHas('employments', $employmentScope)
            ->with([
                'user',
                'permissions',
                'employments' => function (HasMany $query) use ($employmentScope): void {
                    $employmentScope($query);
                    $query->orderByDesc('is_current')->orderByDesc('id');
                },
            ])
            ->orderBy('id')
            ->get();
    }

    /**
     * Keanggotaan ApprovalFlowStep aktif untuk user di perusahaan (langsung
     * sebagai approver user, atau department_head pada departemen employment).
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array{memberships: list<string>, permissions: list<string>}>
     */
    private function approvalMemberships(Collection $employees): array
    {
        $departmentByUserId = [];
        foreach ($employees as $employee) {
            if ($employee->user_id !== null) {
                $departmentByUserId[(int) $employee->user_id] = $employee->employments->first()?->department_id;
            }
        }

        if ($departmentByUserId === []) {
            return [];
        }

        $userIds = array_map('intval', array_keys($departmentByUserId));
        $departmentIds = array_values(array_unique(array_filter(
            array_map(fn ($departmentId): ?int => $departmentId !== null ? (int) $departmentId : null, array_values($departmentByUserId)),
            fn (?int $departmentId): bool => $departmentId !== null,
        )));

        $flows = ApprovalFlow::query()
            ->where('is_active', true)
            ->with(['steps'])
            ->orderBy('id')
            ->get();

        $memberships = [];

        foreach ($flows as $flow) {
            $approvableShort = class_basename((string) $flow->approvable_type);
            $impliedPermissions = self::APPROVAL_PERMISSION_MAP[$approvableShort] ?? [];

            foreach ($flow->steps as $step) {
                $matchedUserIds = [];

                if ($step->approver_type === 'user'
                    && $step->approver_user_id !== null
                    && in_array((int) $step->approver_user_id, $userIds, true)) {
                    $matchedUserIds[] = (int) $step->approver_user_id;
                } elseif ($step->approver_type === 'department_head'
                    && $step->approver_department_id !== null
                    && in_array((int) $step->approver_department_id, $departmentIds, true)) {
                    foreach ($departmentByUserId as $userId => $departmentId) {
                        if ($departmentId !== null && (int) $departmentId === (int) $step->approver_department_id) {
                            $matchedUserIds[] = (int) $userId;
                        }
                    }
                }

                foreach (array_values(array_unique($matchedUserIds)) as $userId) {
                    $memberships[$userId] ??= ['memberships' => [], 'permissions' => []];
                    $memberships[$userId]['memberships'][] = sprintf(
                        '%s:%s:%s',
                        (string) $flow->code,
                        $approvableShort,
                        (string) $step->name,
                    );
                    foreach ($impliedPermissions as $permission) {
                        $memberships[$userId]['permissions'][] = $permission;
                    }
                }
            }
        }

        foreach ($memberships as $userId => $data) {
            $memberships[$userId]['memberships'] = array_values(array_unique($data['memberships']));
            $memberships[$userId]['permissions'] = array_values(array_unique($data['permissions']));
        }

        return $memberships;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array{status: string, findings_count: int, content: string}
     */
    private function evaluateAccessMatrix(Collection $employees): array
    {
        $rows = [];
        $flaggedCount = 0;
        $now = now();

        foreach ($employees as $employee) {
            $employment = $employee->employments->first();
            $terminationDate = $employment?->termination_date;
            $status = strtolower(trim((string) ($employment->employment_status ?? '')));
            $isTerminated = ($terminationDate !== null && ! $terminationDate->isFuture())
                || in_array($status, self::TERMINATED_STATUSES, true);

            $activeTokenCount = 0;
            if ($employee->user !== null) {
                $activeTokenCount = $employee->user->tokens()
                    ->where(function (Builder $query) use ($now): void {
                        $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                    })
                    ->count();
            }

            $flagged = $isTerminated && $activeTokenCount > 0;
            if ($flagged) {
                $flaggedCount++;
            }

            $rows[] = [
                'employee_id' => $employee->employee_id,
                'employee_name' => $employee->name,
                'email' => $employee->email,
                'company_id' => $employment->company_id ?? '',
                'branch_id' => $employment->branch_id ?? '',
                'user_id' => $employee->user_id ?? '',
                'employment_status' => $employment->employment_status ?? '',
                'termination_date' => $terminationDate?->toDateString() ?? '',
                'is_terminated' => $isTerminated ? 'yes' : 'no',
                'assigned_permission_count' => $employee->permissions->count(),
                'active_token_count' => $activeTokenCount,
                'terminated_with_active_token' => $flagged ? 'yes' : 'no',
            ];
        }

        $content = $this->csv(
            [
                'employee_id',
                'employee_name',
                'email',
                'company_id',
                'branch_id',
                'user_id',
                'employment_status',
                'termination_date',
                'is_terminated',
                'assigned_permission_count',
                'active_token_count',
                'terminated_with_active_token',
            ],
            $rows,
        );

        return [
            'status' => $flaggedCount > 0 ? 'warning' : 'pass',
            'findings_count' => $flaggedCount,
            'content' => $content,
        ];
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  array<int, array{memberships: list<string>, permissions: list<string>}>  $approvalMemberships
     * @return array{status: string, findings_count: int, content: string}
     */
    private function evaluateSodMatrix(Collection $employees, array $approvalMemberships): array
    {
        $rows = [];

        foreach ($employees as $employee) {
            $directPermissions = $employee->permissions
                ->pluck('name')
                ->map(fn ($name): string => (string) $name)
                ->values()
                ->all();

            $userId = $employee->user_id !== null ? (int) $employee->user_id : null;
            $membershipData = $userId !== null
                ? ($approvalMemberships[$userId] ?? ['memberships' => [], 'permissions' => []])
                : ['memberships' => [], 'permissions' => []];

            $effectivePermissions = array_values(array_unique([
                ...$directPermissions,
                ...$membershipData['permissions'],
            ]));

            foreach (self::SOD_RULES as $ruleCode => $rule) {
                $leftMatches = array_values(array_intersect($rule['left'], $effectivePermissions));
                $rightMatches = array_values(array_intersect($rule['right'], $effectivePermissions));

                if ($leftMatches === [] || $rightMatches === []) {
                    continue;
                }

                $sources = [];
                foreach ([...$leftMatches, ...$rightMatches] as $permission) {
                    if (in_array($permission, $directPermissions, true)) {
                        $sources['direct_permission'] = true;
                    } else {
                        $sources['approval_flow_membership'] = true;
                    }
                }

                $rows[] = [
                    'employee_id' => $employee->employee_id,
                    'employee_name' => $employee->name,
                    'email' => $employee->email,
                    'rule_code' => $ruleCode,
                    'rule_name' => $rule['name'],
                    'left_permissions' => implode('|', $leftMatches),
                    'right_permissions' => implode('|', $rightMatches),
                    'conflict_source' => implode('|', array_keys($sources)),
                    'approval_flow_memberships' => implode('|', $membershipData['memberships']),
                ];
            }
        }

        $content = $this->csv(
            [
                'employee_id',
                'employee_name',
                'email',
                'rule_code',
                'rule_name',
                'left_permissions',
                'right_permissions',
                'conflict_source',
                'approval_flow_memberships',
            ],
            $rows,
        );

        return [
            'status' => $rows === [] ? 'pass' : 'warning',
            'findings_count' => count($rows),
            'content' => $content,
        ];
    }

    /**
     * @return array{status: string, findings_count: int, content: string}
     */
    private function evaluateJournalIntegrity(
        int $companyId,
        FiscalYear $fiscalYear,
        string $periodStart,
        string $periodEnd,
    ): array {
        $bookCodes = AccountingBook::query()
            ->where('company_id', $companyId)
            ->pluck('code')
            ->map(fn ($code): string => strtoupper(trim((string) $code)))
            ->filter()
            ->values()
            ->all();

        $bookCodes = array_values(array_unique([
            AccountingBook::CODE_STATUTORY,
            ...$bookCodes,
        ]));

        $bookStats = [];

        foreach ($bookCodes as $bookCode) {
            $bookStats[$bookCode] = $this->emptyJournalBookStats();
        }

        $entriesQuery = JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->whereBetween('entry_date', [$periodStart, $periodEnd])
            ->with(['lines']);

        $entriesQuery->chunkById(self::JOURNAL_CHUNK_SIZE, function (Collection $entries) use (&$bookStats, &$bookCodes): void {
            $lineIds = [];
            $entryByLineId = [];

            foreach ($entries as $entry) {
                $bookCode = $this->entryBookCode($entry);

                if (! isset($bookStats[$bookCode])) {
                    $bookCodes[] = $bookCode;
                    $bookStats[$bookCode] = $this->emptyJournalBookStats();
                }

                $bookStats[$bookCode]['posted_entry_count']++;

                $entryDebit = '0.00';
                $entryCredit = '0.00';

                foreach ($entry->lines as $line) {
                    $entryDebit = bcadd($entryDebit, (string) $line->debit, 2);
                    $entryCredit = bcadd($entryCredit, (string) $line->credit, 2);
                    $lineIds[] = $line->id;
                    $entryByLineId[$line->id] = $entry;
                }

                $bookStats[$bookCode]['total_debit'] = bcadd($bookStats[$bookCode]['total_debit'], $entryDebit, 2);
                $bookStats[$bookCode]['total_credit'] = bcadd($bookStats[$bookCode]['total_credit'], $entryCredit, 2);

                if (bccomp($entryDebit, $entryCredit, 2) !== 0) {
                    $bookStats[$bookCode]['unbalanced_entries'][] = [
                        'entry_id' => $entry->id,
                        'entry_number' => (string) $entry->entry_number,
                        'entry_date' => $entry->entry_date->toDateString(),
                        'total_debit' => $entryDebit,
                        'total_credit' => $entryCredit,
                        'difference' => bcsub($entryDebit, $entryCredit, 2),
                    ];
                }

                $entryNumber = strtoupper(trim((string) $entry->entry_number));

                if (str_starts_with($entryNumber, 'CL-') || str_contains($entryNumber, '-CL-')) {
                    $bookStats[$bookCode]['excluded_closing']++;
                } elseif (preg_match('/^JV-(\d{4})-(\d{5})$/', $entryNumber, $matches) === 1) {
                    $year = $matches[1];
                    $sequence = (int) $matches[2];
                    $bookStats[$bookCode]['sequence_counts'][$year][$sequence] =
                        ($bookStats[$bookCode]['sequence_counts'][$year][$sequence] ?? 0) + 1;
                    $bookStats[$bookCode]['jv_entry_count']++;
                } else {
                    $bookStats[$bookCode]['other_non_sequential']++;
                }
            }

            if ($lineIds === []) {
                return;
            }

            foreach (array_chunk($lineIds, self::ACTIVITY_ID_CHUNK_SIZE) as $lineIdChunk) {
                $activities = Activity::query()
                    ->where('subject_type', JournalEntryLine::class)
                    ->whereIn('subject_id', $lineIdChunk)
                    ->whereIn('event', ['updated', 'deleted'])
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();

                foreach ($activities as $activity) {
                    $entry = $entryByLineId[(int) $activity->subject_id] ?? null;

                    if ($entry === null) {
                        continue;
                    }

                    $postedAt = $entry->posted_at;

                    if ($postedAt !== null && $activity->created_at !== null && $activity->created_at->lt($postedAt)) {
                        continue;
                    }

                    $bookCode = $this->entryBookCode($entry);
                    $bookStats[$bookCode]['mutation_logs'][] = [
                        'entry_number' => (string) $entry->entry_number,
                        'line_id' => (int) $activity->subject_id,
                        'event' => (string) $activity->event,
                        'logged_at' => $activity->created_at?->toIso8601String(),
                        '_sort_at' => $activity->created_at?->getTimestamp() ?? 0,
                        '_sort_id' => (int) $activity->id,
                    ];
                }
            }
        });

        $books = [];
        $totalUnbalanced = 0;
        $totalMutations = 0;
        $totalGaps = 0;

        foreach ($bookCodes as $bookCode) {
            $stats = $bookStats[$bookCode];
            $unbalancedEntries = $stats['unbalanced_entries'];

            usort($unbalancedEntries, static function (array $left, array $right): int {
                $byDate = strcmp((string) $left['entry_date'], (string) $right['entry_date']);

                return $byDate !== 0 ? $byDate : ($left['entry_id'] <=> $right['entry_id']);
            });

            $duplicateSequences = [];
            $gaps = [];
            $gapCount = 0;

            foreach ($stats['sequence_counts'] as $year => $counts) {
                foreach ($counts as $sequence => $count) {
                    if ($count > 1) {
                        $duplicateSequences[] = sprintf('JV-%s-%05d', $year, (int) $sequence);
                    }
                }

                $unique = array_map('intval', array_keys($counts));
                sort($unique, SORT_NUMERIC);
                $expected = $unique[0];

                foreach ($unique as $sequence) {
                    if ($sequence > $expected) {
                        $gaps[] = [
                            'prefix' => sprintf('JV-%s', $year),
                            'from' => $expected,
                            'to' => $sequence - 1,
                            'missing_count' => $sequence - $expected,
                        ];
                        $gapCount += $sequence - $expected;
                    }

                    $expected = $sequence + 1;
                }
            }

            $bookMutations = $stats['mutation_logs'];
            usort($bookMutations, static function (array $left, array $right): int {
                $byTime = $left['_sort_at'] <=> $right['_sort_at'];

                return $byTime !== 0 ? $byTime : ($left['_sort_id'] <=> $right['_sort_id']);
            });
            $bookMutations = array_map(static function (array $mutation): array {
                unset($mutation['_sort_at'], $mutation['_sort_id']);

                return $mutation;
            }, $bookMutations);

            $unbalancedCount = count($unbalancedEntries);
            $totalUnbalanced += $unbalancedCount;
            $totalMutations += count($bookMutations);
            $totalGaps += $gapCount;

            $books[] = [
                'book_code' => $bookCode,
                'posted_entry_count' => $stats['posted_entry_count'],
                'total_debit' => $stats['total_debit'],
                'total_credit' => $stats['total_credit'],
                'balanced' => bccomp($stats['total_debit'], $stats['total_credit'], 2) === 0,
                'unbalanced_entry_count' => $unbalancedCount,
                'unbalanced_entries' => $unbalancedEntries,
                'post_posting_mutation_count' => count($bookMutations),
                'post_posting_mutations' => $bookMutations,
                'sequence_analysis' => [
                    'pattern' => 'JV-YYYY-NNNNN',
                    'jv_entry_count' => $stats['jv_entry_count'],
                    'gap_count' => $gapCount,
                    'gaps' => $gaps,
                    'duplicate_sequence_numbers' => $duplicateSequences,
                    'excluded_closing_entry_count' => $stats['excluded_closing'],
                    'other_non_sequential_entry_count' => $stats['other_non_sequential'],
                    'note' => 'Sequence analysis only covers posted JV-YYYY-NNNNN entries; gaps between the lowest and highest observed sequence numbers may arise from deleted draft entries. Closing entries (CL-* and *-CL-*) are excluded to avoid false-positive sequence errors.',
                ],
            ];
        }

        $findings = $totalUnbalanced + $totalMutations + $totalGaps;
        $status = $findings > 0 ? 'warning' : 'pass';

        $payload = [
            'control' => 'CM-01',
            'name' => self::CONTROLS['CM-01']['name'],
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'books' => $books,
            'unbalanced_entry_count' => $totalUnbalanced,
            'post_posting_mutation_count' => $totalMutations,
            'sequence_gap_count' => $totalGaps,
            'status' => $status,
            'findings_count' => $findings,
        ];

        return [
            'status' => $status,
            'findings_count' => $findings,
            'content' => $this->canonicalJson($payload),
        ];
    }

    /**
     * @return array{
     *     posted_entry_count: int,
     *     total_debit: string,
     *     total_credit: string,
     *     unbalanced_entries: list<array<string, mixed>>,
     *     sequence_counts: array<string, array<int, int>>,
     *     excluded_closing: int,
     *     other_non_sequential: int,
     *     jv_entry_count: int,
     *     mutation_logs: list<array<string, mixed>>
     * }
     */
    private function emptyJournalBookStats(): array
    {
        return [
            'posted_entry_count' => 0,
            'total_debit' => '0.00',
            'total_credit' => '0.00',
            'unbalanced_entries' => [],
            'sequence_counts' => [],
            'excluded_closing' => 0,
            'other_non_sequential' => 0,
            'jv_entry_count' => 0,
            'mutation_logs' => [],
        ];
    }

    /**
     * @return array{status: string, findings_count: int, content: string}
     */
    private function evaluatePeriodCutoff(
        int $companyId,
        FiscalYear $fiscalYear,
        string $periodStart,
        string $periodEnd,
    ): array {
        $closings = PeriodClosing::query()
            ->where('company_id', $companyId)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->orderBy('book_code')
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->orderBy('id')
            ->get();

        $entries = JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->whereBetween('entry_date', [$periodStart, $periodEnd])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $closingPayload = [];
        $violations = [];

        foreach ($closings as $closing) {
            $closingBookCode = strtoupper(trim((string) ($closing->book_code ?: AccountingBook::CODE_STATUTORY)));

            try {
                $constituentBooks = array_values(array_unique(array_map(
                    fn (string $code): string => strtoupper(trim($code)),
                    BookQueryScope::resolveConstituentBooks($companyId, $closingBookCode),
                )));
            } catch (Throwable) {
                $constituentBooks = [$closingBookCode];
            }

            $currentlyClosed = $closing->status === 'closed'
                && $closing->closed_at !== null
                && ! ($closing->reopened_at !== null && $closing->reopened_at->gt($closing->closed_at));

            $closingPayload[] = [
                'id' => $closing->id,
                'book_code' => $closing->book_code,
                'period_month' => $closing->period_month,
                'period_year' => $closing->period_year,
                'closing_type' => $closing->closing_type,
                'status' => $closing->status,
                'closed_at' => $closing->closed_at?->toIso8601String(),
                'reopened_at' => $closing->reopened_at?->toIso8601String(),
                'currently_closed' => $currentlyClosed,
                'constituent_book_codes' => $constituentBooks,
            ];

            if (! $currentlyClosed) {
                continue;
            }

            $closedAt = $closing->closed_at;

            foreach ($entries as $entry) {
                $entryBook = $this->entryBookCode($entry);

                if (! in_array($entryBook, $constituentBooks, true)) {
                    continue;
                }

                $entryDate = $entry->entry_date;
                if (! $this->dateFallsInClosing($closing, $entryDate, $fiscalYear)) {
                    continue;
                }

                $postedAt = $entry->posted_at;
                if ($postedAt !== null && ! $postedAt->gt($closedAt)) {
                    continue;
                }

                $violations[] = [
                    'closing_book_code' => $closing->book_code,
                    'entry_book_code' => $entryBook,
                    'entry_id' => $entry->id,
                    'entry_number' => (string) $entry->entry_number,
                    'entry_date' => $entryDate->toDateString(),
                    'posted_at' => $postedAt?->toIso8601String(),
                    'period_closing_id' => $closing->id,
                    'closing_type' => $closing->closing_type,
                    'period_year' => $closing->period_year,
                    'period_month' => $closing->period_month,
                    'closed_at' => $closedAt->toIso8601String(),
                    'reason' => $postedAt === null ? 'posted_at_missing' : 'posted_after_period_closed',
                    'cross_book_coupled' => $entryBook !== $closingBookCode,
                ];
            }
        }

        $closedCount = count(array_filter(
            $closingPayload,
            fn (array $row): bool => (bool) $row['currently_closed'],
        ));
        $status = $violations === [] ? 'pass' : 'warning';

        $payload = [
            'control' => 'OP-01',
            'name' => self::CONTROLS['OP-01']['name'],
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'period_closings' => $closingPayload,
            'closed_period_count' => $closedCount,
            'violation_count' => count($violations),
            'violations' => $violations,
            'status' => $status,
            'findings_count' => count($violations),
        ];

        return [
            'status' => $status,
            'findings_count' => count($violations),
            'content' => $this->canonicalJson($payload),
        ];
    }

    /**
     * @return array{status: string, findings_count: int, content: string}
     */
    private function evaluateSecurityAndHealth(
        int $companyId,
        string $periodStart,
        string $periodEnd,
    ): array {
        $userIds = Employee::query()
            ->whereNotNull('user_id')
            ->whereHas('employments', function (Builder $query) use ($companyId): void {
                $query->where(function (Builder $inner) use ($companyId): void {
                    $inner->whereHas('branch', fn (Builder $branch) => $branch->where('company_id', $companyId))
                        ->orWhere(function (Builder $noBranch) use ($companyId): void {
                            $noBranch->whereNull('branch_id')->where('company_id', $companyId);
                        });
                });
            })
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $emails = $userIds === []
            ? []
            : User::query()
                ->whereIn('id', $userIds)
                ->pluck('email')
                ->filter()
                ->map(fn ($email): string => (string) $email)
                ->values()
                ->all();

        $eventCounts = [];
        $recentEvents = [];
        $totalSecurityEvents = 0;
        $lastEventAt = null;

        if ($userIds !== [] || $emails !== []) {
            $baseQuery = SecurityLog::query()->where(function (Builder $query) use ($userIds, $emails): void {
                $query->whereIn('user_id', $userIds);

                if ($emails !== []) {
                    $emailCondition = function (Builder $emailQuery) use ($emails): void {
                        $emailQuery->whereNull('user_id')->whereIn('attempted_email', $emails);
                    };

                    $query->orWhere($emailCondition);
                }
            });

            $totalSecurityEvents = (clone $baseQuery)->count();
            $lastEventAt = (clone $baseQuery)->max('created_at');

            $eventCounts = (clone $baseQuery)
                ->selectRaw('event, COUNT(*) as aggregate')
                ->groupBy('event')
                ->orderBy('event')
                ->pluck('aggregate', 'event')
                ->map(fn ($count): int => (int) $count)
                ->all();

            $recentEvents = (clone $baseQuery)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(20)
                ->get(['id', 'event', 'user_id', 'created_at'])
                ->map(fn (SecurityLog $log): array => [
                    'id' => $log->id,
                    'event' => $log->event,
                    'user_id' => $log->user_id,
                    'created_at' => $log->created_at->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $components = [];
        $overall = 'failed';

        try {
            $results = $this->healthRunner->run();
            $components = $results->map(fn (Result $result): array => [
                'name' => $result->check->getName(),
                'label' => $result->check->getLabel(),
                'status' => (string) $result->status,
                'summary' => $result->getShortSummary(),
            ])->values()->all();

            $statuses = array_map(fn (array $component): string => $component['status'], $components);

            if ($statuses === []) {
                $overall = 'unknown';
            } elseif (array_intersect($statuses, ['failed', 'crashed']) !== []) {
                $overall = 'failed';
            } elseif (in_array('warning', $statuses, true)) {
                $overall = 'warning';
            } else {
                $overall = 'ok';
            }
        } catch (Throwable) {
            $components = [];
            $overall = 'failed';
        }

        $status = $overall === 'ok' ? 'pass' : 'warning';
        $statuses = array_map(fn (array $component): string => $component['status'], $components);
        $nonOkCount = count(array_filter(
            $statuses,
            fn (string $componentStatus): bool => ! in_array($componentStatus, ['ok', 'skipped'], true),
        ));
        $findingsCount = $status === 'pass' ? 0 : max($nonOkCount, 1);

        $payload = [
            'control' => 'BC-01',
            'name' => self::CONTROLS['BC-01']['name'],
            'company_id' => $companyId,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'security_logs' => [
                'total_events' => $totalSecurityEvents,
                'event_counts' => $eventCounts,
                'failed_login_count' => $eventCounts[SecurityLog::EVENT_LOGIN_FAILED] ?? 0,
                'last_event_at' => $lastEventAt !== null
                    ? Carbon::parse((string) $lastEventAt)->toIso8601String()
                    : null,
                'recent_events' => $recentEvents,
                'scope_note' => 'Scoped to users linked to employees in the selected company; no cross-company security logs included.',
            ],
            'system_health' => [
                'overall' => $overall,
                'checked_at' => now()->toIso8601String(),
                'components' => $components,
            ],
            'status' => $status,
            'findings_count' => $findingsCount,
        ];

        return [
            'status' => $status,
            'findings_count' => $findingsCount,
            'content' => $this->canonicalJson($payload),
        ];
    }

    private function entryBookCode(JournalEntry $entry): string
    {
        return strtoupper(trim((string) ($entry->book_code ?: AccountingBook::CODE_STATUTORY)));
    }

    private function dateFallsInClosing(PeriodClosing $closing, Carbon $date, FiscalYear $fiscalYear): bool
    {
        if ($closing->closing_type === 'annual') {
            return $date->gte($fiscalYear->start_date) && $date->lte($fiscalYear->end_date);
        }

        return (int) $closing->period_year === $date->year
            && (int) $closing->period_month === $date->month;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<int|string, mixed>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        try {
            fputcsv(
                $handle,
                array_map(
                    fn (string $header): string => SpreadsheetArchiveGuard::sanitizeCellString($header),
                    $headers,
                ),
                ',',
                '"',
                '',
            );

            foreach ($rows as $row) {
                $cells = [];
                foreach ($row as $cell) {
                    $cells[] = SpreadsheetArchiveGuard::sanitizeCellString($this->cellToString($cell));
                }

                fputcsv($handle, $cells, ',', '"', '');
            }

            rewind($handle);
            $content = stream_get_contents($handle);

            return $content === false ? '' : $content;
        } finally {
            fclose($handle);
        }
    }

    private function cellToString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function canonicalJson(array $data): string
    {
        return json_encode(
            $this->sortRecursive($data),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        );
    }

    private function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->sortRecursive($item), $value);
        }

        ksort($value, SORT_STRING);

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortRecursive($item);
        }

        return $value;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function buildZip(array $files): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'itgc-audit-');

        if ($tempPath === false) {
            throw new RuntimeException('Unable to create temporary ITGC audit archive.');
        }

        try {
            $zip = new ZipArchive;

            if ($zip->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to open temporary ITGC audit archive.');
            }

            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }

            $zip->close();

            $bytes = file_get_contents($tempPath);

            if ($bytes === false) {
                throw new RuntimeException('Unable to read temporary ITGC audit archive.');
            }

            return $bytes;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }
}
