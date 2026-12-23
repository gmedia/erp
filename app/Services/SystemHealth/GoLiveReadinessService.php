<?php

namespace App\Services\SystemHealth;

use App\Actions\SalesOrders\ResolveDefaultRevenueAccountAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Health\SystemHealthMessage;
use App\Health\SystemHealthSanitizer;
use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\BpjsRateConfig;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\LeaveType;
use App\Models\MigrationBatch;
use App\Models\OvertimeRateConfig;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\Pipeline;
use App\Models\Pph21ProgressiveBracket;
use App\Models\Pph21PtkpConfig;
use App\Models\Pph21TerBracket;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use App\Support\LocaleJsonTranslator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Spatie\Health\ResultStores\EloquentHealthResultStore;
use Spatie\Health\ResultStores\StoredCheckResults\StoredCheckResult;

/**
 * Checklist kesiapan go-live (V31-PR6, #1782). Stateless dan aman untuk Octane:
 * tidak ada properti yang hidup lebih lama dari satu panggilan evaluate().
 *
 * Cek perusahaan memakai CompanyQueryScope; cek instalasi (tahun fiskal, COA,
 * kredensial bawaan, kesehatan operasional) memang global karena tabelnya tidak
 * memiliki `company_id`. Kesehatan operasional hanya membaca hasil tersimpan
 * Spatie Health — tidak pernah menjalankan probe S3/LLM saat GET.
 *
 * @phpstan-type ReadinessCheck array{
 *     code: string,
 *     scope: 'company'|'installation',
 *     status: 'ok'|'warning'|'failed',
 *     title_key: string,
 *     detail_key: string,
 *     detail_params: array<string, string>,
 *     action_url: string
 * }
 */
class GoLiveReadinessService
{
    /**
     * Akun demo yang dibuat seeder dengan kata sandi bawaan `password`.
     *
     * @var list<string>
     */
    private const DEMO_ACCOUNTS = [
        'rina.kartika@example.com',
        'admin@example.com',
        'manager.hr@example.com',
        'director.finance@example.com',
        'staff.it@example.com',
    ];

    /**
     * Nama cek kesehatan tersimpan yang menjadi bagian kesiapan operasional.
     *
     * @var list<string>
     */
    private const OPERATIONAL_HEALTH_CHECKS = [
        'backup',
        'queue',
        'scheduler',
        'production_config',
    ];

    /**
     * Program BPJS yang selalu dihitung payroll. Tarif JKK dipilih per karyawan, jadi cukup salah satu yang ada.
     *
     * @var list<string>
     */
    private const BPJS_PROGRAMS = ['jkn', 'jht', 'jp', 'jkm'];

    /**
     * Nama perusahaan generik yang dianggap placeholder.
     *
     * @var list<string>
     */
    private const PLACEHOLDER_NAMES = [
        'company',
        'default company',
        'pt. default company',
        'pt default company',
        'demo company',
        'example company',
        'test company',
        'sample company',
        'perusahaan',
        'perusahaan contoh',
    ];

    /**
     * @return array{
     *     overall_status: 'ready'|'attention'|'blocked',
     *     score: int,
     *     max_score: int,
     *     company_id: int,
     *     checks: list<ReadinessCheck>
     * }
     */
    public static function evaluate(int $companyId): array
    {
        return (new self)->evaluateCompany($companyId);
    }

    /**
     * @return array{
     *     overall_status: 'ready'|'attention'|'blocked',
     *     score: int,
     *     max_score: int,
     *     company_id: int,
     *     checks: list<ReadinessCheck>
     * }
     */
    private function evaluateCompany(int $companyId): array
    {
        $checks = [
            $this->companyProfileCheck($companyId),
            $this->branchesAndWarehousesCheck($companyId),
            $this->taxRulesCheck($companyId),
            $this->cutoverMigrationCheck($companyId),
            $this->payrollApprovalCheck($companyId),
            $this->fiscalYearCheck(),
            $this->coaStructureCheck(),
            $this->salesRevenueAccountCheck(),
            $this->purchaseApprovalCheck(),
            $this->payrollRatesCheck(),
            $this->referenceDataCheck(),
            $this->defaultCredentialsCheck(),
            $this->operationalHealthCheck(),
        ];

        $score = 0;
        $hasWarning = false;
        $hasFailed = false;

        foreach ($checks as $check) {
            if ($check['status'] === 'ok') {
                $score++;
            } elseif ($check['status'] === 'warning') {
                $hasWarning = true;
            } else {
                $hasFailed = true;
            }
        }

        $overall = $hasFailed ? 'blocked' : ($hasWarning ? 'attention' : 'ready');

        return [
            'overall_status' => $overall,
            'score' => $score,
            'max_score' => count($checks),
            'company_id' => $companyId,
            'checks' => $checks,
        ];
    }

    /**
     * @return ReadinessCheck
     */
    private function companyProfileCheck(int $companyId): array
    {
        $company = Company::query()
            ->whereKey($companyId)
            ->where('is_active', true)
            ->first();

        if ($company === null) {
            return $this->makeCheck(
                'company_profile',
                'company',
                'failed',
                'system_health.readiness.details.company_profile_not_found',
                [],
                '/companies',
            );
        }

        $missing = [];

        if ($this->isPlaceholderCompanyName((string) $company->name)) {
            $missing[] = 'name';
        }

        if (trim((string) $company->tax_id) === '') {
            $missing[] = 'tax_id';
        }

        if ($company->base_currency_id === null) {
            $missing[] = 'base_currency';
        }

        if (! $this->companyHasLogo($company, $companyId)) {
            $missing[] = 'logo';
        }

        if ($missing !== []) {
            return $this->makeCheck(
                'company_profile',
                'company',
                'failed',
                'system_health.readiness.details.company_profile_incomplete',
                ['fields' => implode(', ', $missing)],
                '/companies',
            );
        }

        return $this->makeCheck(
            'company_profile',
            'company',
            'ok',
            'system_health.readiness.details.company_profile_ok',
            [],
            '/companies',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function branchesAndWarehousesCheck(int $companyId): array
    {
        $branchQuery = Branch::query();
        CompanyQueryScope::apply($branchQuery, $companyId);

        $warehouseQuery = Warehouse::query();
        CompanyQueryScope::apply($warehouseQuery, $companyId);

        $branches = $branchQuery->count();
        $warehouses = $warehouseQuery->count();

        return $this->makeCheck(
            'branches_and_warehouses',
            'company',
            $branches > 0 && $warehouses > 0 ? 'ok' : 'failed',
            'system_health.readiness.details.branches_and_warehouses',
            [
                'branches' => (string) $branches,
                'warehouses' => (string) $warehouses,
            ],
            '/branches',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function taxRulesCheck(int $companyId): array
    {
        $query = TaxRule::query()->where('is_active', true);
        CompanyQueryScope::apply($query, $companyId);

        $count = $query->count();

        return $this->makeCheck(
            'tax_rules',
            'company',
            $count > 0 ? 'ok' : 'failed',
            'system_health.readiness.details.tax_rules',
            ['count' => (string) $count],
            '/tax-rules',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function cutoverMigrationCheck(int $companyId): array
    {
        $committed = MigrationBatch::query()
            ->where('company_id', $companyId)
            ->where('status', MigrationBatch::STATUS_COMMITTED)
            ->exists();

        if ($committed) {
            return $this->makeCheck(
                'cutover_migration',
                'company',
                'ok',
                'system_health.readiness.details.cutover_migration_committed',
                [],
                '/settings/data-migration',
            );
        }

        $hasBatch = MigrationBatch::query()
            ->where('company_id', $companyId)
            ->exists();

        return $this->makeCheck(
            'cutover_migration',
            'company',
            'warning',
            $hasBatch
                ? 'system_health.readiness.details.cutover_migration_pending'
                : 'system_health.readiness.details.cutover_migration_not_used',
            [],
            '/settings/data-migration',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function payrollApprovalCheck(int $companyId): array
    {
        $flowIds = $this->activeApprovalFlows([PayrollRun::class])->pluck('id');
        $blockedBranches = $this->branchesPaidWithTheirApprover($companyId, $flowIds);

        [$status, $detailKey] = match (true) {
            $flowIds->isEmpty() => ['failed', 'system_health.readiness.details.payroll_approval_missing'],
            $blockedBranches > 0 => ['warning', 'system_health.readiness.details.payroll_approval_blocked'],
            default => ['ok', 'system_health.readiness.details.payroll_approval_ok'],
        };

        return $this->makeCheck(
            'payroll_approval',
            'company',
            $status,
            $detailKey,
            ['branches' => (string) $blockedBranches],
            '/approval-flows',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function fiscalYearCheck(): array
    {
        $today = now()->toDateString();

        $covering = FiscalYear::query()
            ->where('status', 'open')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderByDesc('start_date')
            ->first();

        if ($covering !== null) {
            return $this->makeCheck(
                'fiscal_year',
                'installation',
                'ok',
                'system_health.readiness.details.fiscal_year_ok',
                ['name' => (string) $covering->name],
                '/fiscal-years',
            );
        }

        $hasOpenFiscalYear = FiscalYear::query()->where('status', 'open')->exists();

        return $this->makeCheck(
            'fiscal_year',
            'installation',
            'failed',
            $hasOpenFiscalYear
                ? 'system_health.readiness.details.fiscal_year_not_covering'
                : 'system_health.readiness.details.fiscal_year_missing',
            [],
            '/fiscal-years',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function coaStructureCheck(): array
    {
        $activeVersions = CoaVersion::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        if ($activeVersions->isEmpty()) {
            return $this->makeCheck(
                'coa_structure',
                'installation',
                'failed',
                'system_health.readiness.details.coa_structure',
                ['version' => '-', 'accounts' => '0'],
                '/coa-versions',
            );
        }

        $postableAccounts = Account::query()
            ->whereIn('coa_version_id', $activeVersions->pluck('id'))
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->count();

        $versionName = (string) $activeVersions->first()->name;

        return $this->makeCheck(
            'coa_structure',
            'installation',
            $postableAccounts > 0 ? 'ok' : 'failed',
            'system_health.readiness.details.coa_structure',
            [
                'version' => $versionName,
                'accounts' => (string) $postableAccounts,
            ],
            '/coa-versions',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function salesRevenueAccountCheck(): array
    {
        $account = app(ResolveDefaultRevenueAccountAction::class)->execute(now()->toDateString());

        return $this->makeCheck(
            'sales_revenue_account',
            'installation',
            $account !== null ? 'ok' : 'failed',
            $account !== null
                ? 'system_health.readiness.details.sales_revenue_account_ok'
                : 'system_health.readiness.details.sales_revenue_account_missing',
            [
                'code' => ResolveDefaultRevenueAccountAction::ACCOUNT_CODE,
                ...($account !== null ? ['name' => (string) $account->name] : []),
            ],
            '/accounts',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function purchaseApprovalCheck(): array
    {
        $documents = [PurchaseRequest::class, PurchaseOrder::class];
        $pipelines = Pipeline::query()
            ->whereIn('entity_type', $documents)
            ->where('is_active', true)
            ->distinct()
            ->count('entity_type');
        $flows = $this->activeApprovalFlows($documents)->distinct()->count('approvable_type');

        return $this->makeCheck(
            'purchase_approval',
            'installation',
            $pipelines === count($documents) && $flows === count($documents) ? 'ok' : 'failed',
            'system_health.readiness.details.purchase_approval',
            [
                'pipelines' => (string) $pipelines,
                'flows' => (string) $flows,
                'total' => (string) count($documents),
            ],
            '/approval-flows',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function payrollRatesCheck(): array
    {
        $today = now()->toDateString();
        $bpjs = BpjsRateConfig::query()->effectiveOn($today)->distinct()->pluck('program');
        $ptkp = Pph21PtkpConfig::query()->effectiveOn($today)->count();
        $ter = Pph21TerBracket::query()->effectiveOn($today)->count();
        $progressive = Pph21ProgressiveBracket::query()->effectiveOn($today)->count();

        $bpjsComplete = collect(self::BPJS_PROGRAMS)->diff($bpjs)->isEmpty()
            && $bpjs->contains(fn (string $program): bool => str_starts_with($program, 'jkk_'));

        return $this->makeCheck(
            'payroll_rates',
            'installation',
            $bpjsComplete && $ptkp > 0 && $ter > 0 && $progressive > 0 ? 'ok' : 'failed',
            'system_health.readiness.details.payroll_rates',
            [
                'bpjs' => (string) $bpjs->count(),
                'ptkp' => (string) $ptkp,
                'ter' => (string) $ter,
                'progressive' => (string) $progressive,
            ],
            '/hr/payroll-settings',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function referenceDataCheck(): array
    {
        $counts = [
            'units' => Unit::query()->count(),
            'leave_types' => LeaveType::query()->where('is_active', true)->count(),
            'components' => PayrollComponent::query()->where('is_active', true)->count(),
            'overtime' => OvertimeRateConfig::query()->where('is_active', true)->count(),
        ];

        return $this->makeCheck(
            'reference_data',
            'installation',
            in_array(0, $counts, true) ? 'failed' : 'ok',
            'system_health.readiness.details.reference_data',
            array_map(strval(...), $counts),
            '/units',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function defaultCredentialsCheck(): array
    {
        $users = User::query()
            ->whereIn('email', self::DEMO_ACCOUNTS)
            ->get(['id', 'email', 'password']);

        $usingDefault = 0;

        foreach ($users as $user) {
            $hash = (string) $user->password;

            if ($hash === '') {
                continue;
            }

            $cacheKey = "readiness:default_pw:{$user->id}:" . hash('sha256', $hash);

            $isDefault = Cache::remember(
                $cacheKey,
                3600,
                fn (): bool => Hash::check('password', $hash),
            );

            if ($isDefault) {
                $usingDefault++;
            }
        }

        if ($usingDefault > 0) {
            return $this->makeCheck(
                'default_credentials',
                'installation',
                'warning',
                'system_health.readiness.details.default_credentials_in_use',
                ['count' => (string) $usingDefault],
                '/users',
            );
        }

        return $this->makeCheck(
            'default_credentials',
            'installation',
            'ok',
            'system_health.readiness.details.default_credentials_ok',
            [],
            '/users',
        );
    }

    /**
     * @return ReadinessCheck
     */
    private function operationalHealthCheck(): array
    {
        $latest = (new EloquentHealthResultStore)->latestResults();

        if ($latest === null) {
            return $this->makeCheck(
                'operational_health',
                'installation',
                'warning',
                'system_health.readiness.details.operational_health_never_checked',
                [],
                '/system-health',
            );
        }

        /** @var array<string, StoredCheckResult> $stored */
        $stored = [];

        foreach ($latest->storedCheckResults as $result) {
            $stored[$result->name] = $result;
        }

        $failed = null;
        $warning = null;
        $missing = [];

        foreach (self::OPERATIONAL_HEALTH_CHECKS as $name) {
            $result = $stored[$name] ?? null;

            if ($result === null) {
                $missing[] = $name;

                continue;
            }

            $status = strtolower((string) $result->status);

            if (in_array($status, ['failed', 'crashed'], true)) {
                $failed ??= $result;
            } elseif ($status !== 'ok') {
                $warning ??= $result;
            }
        }

        if ($failed !== null) {
            return $this->makeCheck(
                'operational_health',
                'installation',
                'failed',
                'system_health.readiness.details.operational_health_failed',
                ['detail' => $this->storedHealthDetail($failed)],
                '/system-health',
            );
        }

        if ($missing !== []) {
            return $this->makeCheck(
                'operational_health',
                'installation',
                'warning',
                'system_health.readiness.details.operational_health_missing',
                ['checks' => implode(', ', $missing)],
                '/system-health',
            );
        }

        if ($warning !== null) {
            return $this->makeCheck(
                'operational_health',
                'installation',
                'warning',
                'system_health.readiness.details.operational_health_warning',
                ['detail' => $this->storedHealthDetail($warning)],
                '/system-health',
            );
        }

        return $this->makeCheck(
            'operational_health',
            'installation',
            'ok',
            'system_health.readiness.details.operational_health_ok',
            [],
            '/system-health',
        );
    }

    /**
     * @param  list<class-string>  $approvableTypes
     * @return Builder<ApprovalFlow>
     */
    private function activeApprovalFlows(array $approvableTypes): Builder
    {
        return ApprovalFlow::query()
            ->whereIn('approvable_type', $approvableTypes)
            ->where('is_active', true)
            ->whereHas('steps');
    }

    /**
     * Jumlah cabang yang payroll-nya tertahan: penyetujunya ikut digaji di cabang yang sama dengan karyawan lain,
     * sedangkan penerima gaji dilarang menyetujui (PayrollRun::forbidsSelfApprovalUserIds()).
     *
     * @param  Collection<int, int>  $flowIds
     */
    private function branchesPaidWithTheirApprover(int $companyId, Collection $flowIds): int
    {
        $approvers = ApprovalFlowStep::query()->whereIn('approval_flow_id', $flowIds)->select('approver_user_id');
        $employments = Employment::query()->where('company_id', $companyId)->where('is_current', true);
        $isApprover = fn (Builder $employee): Builder => $employee->whereIn('user_id', $approvers);

        return $employments->clone()
            ->whereIn('branch_id', $employments->clone()->whereHas('employee', $isApprover)->select('branch_id'))
            ->whereDoesntHave('employee', $isApprover)
            ->distinct()
            ->count('branch_id');
    }

    private function companyHasLogo(Company $company, int $companyId): bool
    {
        if (trim((string) $company->logo_path) !== '') {
            return true;
        }

        $isDefaultCompany = $company->is_default
            || $companyId === app(CompanyScopeResolver::class)->defaultCompanyId();

        if (! $isDefaultCompany) {
            return false;
        }

        return trim((string) Setting::get('company_logo_path', '')) !== '';
    }

    private function isPlaceholderCompanyName(string $name): bool
    {
        $normalized = strtolower(trim($name));

        if ($normalized === '' || in_array($normalized, self::PLACEHOLDER_NAMES, true)) {
            return true;
        }

        return preg_match(
            '/\b(placeholder|dummy|sample|demo|contoh|default company|example company|test company)\b/i',
            $normalized,
        ) === 1;
    }

    private function storedHealthDetail(StoredCheckResult $result): string
    {
        $raw = trim((string) $result->notificationMessage);

        if ($raw === '') {
            $raw = trim((string) $result->shortSummary);
        }

        $meta = (array) $result->meta;
        $code = $meta['message_code'] ?? null;

        if (is_string($code) && trim($code) !== '') {
            $params = is_array($meta['message_params'] ?? null) ? $meta['message_params'] : [];
        } else {
            $resolved = SystemHealthMessage::fromPackage($raw, $meta);
            $code = $resolved['code'];
            $params = $resolved['params'];
        }

        $translated = $this->resolveStoredHealthMessage(
            is_string($code) ? $code : null,
            $params,
        );

        $clean = $this->sanitizeHealthDetail($translated ?? $raw);

        return $clean !== '' ? $clean : $result->name;
    }

    /**
     * @param  array<array-key, mixed>  $params
     */
    private function resolveStoredHealthMessage(?string $code, array $params): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        $sanitizedParams = [];

        foreach ($params as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $sanitizedParams[(string) $name] = $this->sanitizeHealthDetail((string) $value);
            }
        }

        $translated = __($code, $sanitizedParams);

        if (! is_string($translated) || $translated === '' || $translated === $code) {
            $translated = LocaleJsonTranslator::get($code, $sanitizedParams);
        }

        $translated = $this->interpolateHealthMessage($translated, $sanitizedParams);

        if ($translated === '' || $translated === $code) {
            return null;
        }

        return $translated;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function interpolateHealthMessage(string $message, array $params): string
    {
        $replacements = [];

        foreach ($params as $name => $value) {
            $replacements['{' . $name . '}'] = $value;
            $replacements[':' . $name] = $value;
        }

        return strtr($message, $replacements);
    }

    private function sanitizeHealthDetail(string $detail): string
    {
        $clean = SystemHealthSanitizer::message($detail);
        $clean = preg_replace('/\b[A-Z][A-Z0-9_]{2,}\s*=\s*\S+/', '[kredensial disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('#(?:\b[A-Za-z]:\\\\|/)[^\s,;]+#', '[path disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);

        if (strlen($clean) > 200) {
            $clean = rtrim(substr($clean, 0, 197)) . '...';
        }

        return $clean;
    }

    /**
     * @param  'company'|'installation'  $scope
     * @param  'ok'|'warning'|'failed'  $status
     * @param  array<string, string>  $detailParams
     * @return ReadinessCheck
     */
    private function makeCheck(
        string $code,
        string $scope,
        string $status,
        string $detailKey,
        array $detailParams,
        string $actionUrl,
    ): array {
        return [
            'code' => $code,
            'scope' => $scope,
            'status' => $status,
            'title_key' => "system_health.readiness.checks.{$code}.title",
            'detail_key' => $detailKey,
            'detail_params' => $detailParams,
            'action_url' => $actionUrl,
        ];
    }
}
