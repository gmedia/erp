<?php

namespace App\Support\Access;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Menentukan branch_id yang boleh diakses seorang user.
 *
 * Tidak pernah membaca Auth::user(): caller wajib meneruskan user secara eksplisit
 * (controller lewat trait ResolvesBranchScope, tool asisten/queue lewat argumen).
 *
 * Mode non-strict (default) mempertahankan perilaku controller existing 100%:
 * - view_all_branches → requested branch_id dihormati (null = semua cabang).
 * - Cabang user terisi → dipaksa ke cabang user, request diabaikan.
 * - Tanpa cabang → requested branch_id dikembalikan apa adanya.
 *
 * Batasan perusahaan (T4D-PR3a, #1082): bila `$companyId` (perusahaan aktif) diteruskan, cabang
 * hasil resolusi wajib milik perusahaan itu, selain itu 403 (fail-closed). Tanpa `$companyId`
 * (instalasi single-company / caller lama) perilaku tidak berubah.
 *
 * Mode strict (tool asisten & caller baru) menolak akses alih-alih diam-diam
 * mengabaikan request, lalu melempar ApiErrorException 403.
 */
class BranchScopeResolver
{
    /**
     * Status employment yang menandakan hubungan kerja sudah berakhir.
     *
     * @var list<string>
     */
    private const TERMINATED_EMPLOYMENT_STATUSES = [
        'terminated',
        'resigned',
        'inactive',
        'dismissed',
        'retired',
    ];

    /**
     * @return int|null null = unscoped (semua cabang); int = cabang yang dipaksa/diizinkan
     *
     * @throws ApiErrorException 403 `assistant.*` hanya bila $strict = true; 403 `company.scope_forbidden`
     *                           bila cabang hasil resolusi bukan milik $companyId
     */
    public function resolve(?User $user, ?int $requestedBranchId, bool $strict = false, ?int $companyId = null): ?int
    {
        $branchId = $strict
            ? $this->resolveStrict($user, $requestedBranchId)
            : $this->resolveLegacy($user, $requestedBranchId);

        return $this->constrainToCompany($branchId, $companyId);
    }

    /**
     * Cabang yang boleh diakses user di dalam perusahaan aktif. User yang terikat satu cabang hanya
     * mendapat cabangnya (bila milik perusahaan itu); user view_all_branches mendapat seluruh cabang
     * perusahaan.
     *
     * @return list<int>
     */
    public function allowedBranchIds(?User $user, int $companyId): array
    {
        // Fail-closed: tanpa user tidak ada cabang; user tanpa view_all_companies hanya boleh
        // perusahaannya sendiri (view_all_branches tidak melintasi batas perusahaan).
        if ($user === null || ! $this->userMayAccessCompany($user, $companyId)) {
            return [];
        }

        $employee = $user->employee;

        // Karyawan yang punya riwayat employment tanpa employment aktif (is_current) tidak boleh
        // jatuh ke "semua cabang perusahaan". Employee tanpa baris employment sama sekali tetap
        // memakai mode legacy "tanpa cabang". Baris currentEmployment yang sudah diterminasi
        // tetap dihormati di jalur legacy (lihat hasTerminatedEmployment) agar anti-oracle 404
        // pada controller tetap memakai cabang sendiri; jalur strict tetap memeriksa terminasi.
        if ($employee !== null && $this->hasTerminatedEmployment($employee)) {
            return [];
        }

        $query = Branch::query();
        $this->whereBranchInCompany($query, $companyId);

        if (! $this->userCanViewAllBranches($user)) {
            $ownBranchId = $this->resolveUserBranchId($user);

            if ($ownBranchId !== null) {
                $query->whereKey($ownBranchId);
            }
        }

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Cabang yang boleh diakses user untuk proses baru yang wajib fail-closed (Scheduled Pivot BI).
     *
     * Berbeda dari {@see allowedBranchIds()}: wajib ada employment aktif (is_current, belum
     * diterminasi) di perusahaan aktif, dan user tanpa view_all_branches yang tidak terikat cabang
     * mendapat himpunan kosong (bukan semua cabang perusahaan).
     *
     * @return list<int>
     */
    public function strictAllowedBranchIds(?User $user, int $companyId): array
    {
        if ($user === null || ! $this->userMayAccessCompany($user, $companyId)) {
            return [];
        }

        $employee = $user->employee;

        if ($employee === null) {
            return [];
        }

        $employment = $employee->currentEmployment;

        if ($employment === null || ! $employment->is_current || $this->isTerminatedEmployment($employment)) {
            return [];
        }

        $employmentCompanyId = $employment->company_id ?? $employment->branch?->company_id;

        if ($employmentCompanyId === null || (int) $employmentCompanyId !== $companyId) {
            return [];
        }

        $query = Branch::query();
        $this->whereBranchInCompany($query, $companyId);

        if (! $this->userCanViewAllBranches($user)) {
            $ownBranchId = $employment->branch_id;

            if ($ownBranchId === null) {
                return [];
            }

            $query->whereKey($ownBranchId);
        }

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Pastikan cabang (bila ada) milik perusahaan aktif; null/tanpa perusahaan = tidak ada batasan.
     *
     * @throws ApiErrorException 403 bila cabang milik perusahaan lain
     */
    public function constrainToCompany(?int $branchId, ?int $companyId): ?int
    {
        if ($branchId === null || $companyId === null) {
            return $branchId;
        }

        $inCompany = $this->whereBranchInCompany(Branch::query()->whereKey($branchId), $companyId)->exists();

        if (! $inCompany) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $branchId;
    }

    /**
     * @return bool true bila user boleh melihat seluruh cabang.
     */
    public function userCanViewAllBranches(?User $user): bool
    {
        return $user?->employee?->hasPermission('view_all_branches') ?? false;
    }

    public function resolveUserBranchId(?User $user): ?int
    {
        return $user?->employee?->currentEmployment?->branch_id;
    }

    /**
     * Menerapkan scope cabang ke query. Employee memakai relasi currentEmployment
     * karena kolom branch_id berada di tabel employments.
     *
     * Bila `$branchId` null tetapi `$companyId` (perusahaan aktif) diberikan, query tetap dibatasi ke
     * cabang yang diizinkan user di perusahaan itu (tanpa kebocoran lintas perusahaan; tanpa user = kosong).
     * Tanpa `$companyId` perilaku lama tidak berubah.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function applyScope(Builder $query, ?int $branchId, string $modelClass, ?int $companyId = null, ?User $user = null): Builder
    {
        if ($branchId === null) {
            if ($companyId === null) {
                return $query;
            }

            return $this->applyBranchIds($query, $this->allowedBranchIds($user, $companyId), $modelClass);
        }

        if ($modelClass === Employee::class) {
            return $query->whereHas('currentEmployment', fn (Builder $q) => $q->where('branch_id', $branchId));
        }

        return $query->where('branch_id', $branchId);
    }

    /**
     * Cabang legacy tanpa `company_id` dianggap milik perusahaan default (selaras CompanyQueryScope).
     *
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private function whereBranchInCompany(Builder $query, int $companyId): Builder
    {
        if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
            return $query->where(fn (Builder $inner) => $inner->where('company_id', $companyId)->orWhereNull('company_id'));
        }

        return $query->where('company_id', $companyId);
    }

    private function userMayAccessCompany(User $user, int $companyId): bool
    {
        $companies = app(CompanyScopeResolver::class);

        if ($companies->userCanViewAllCompanies($user)) {
            return true;
        }

        return ($companies->userCompanyId($user) ?? $companies->defaultCompanyId()) === $companyId;
    }

    private function hasTerminatedEmployment(Employee $employee): bool
    {
        // Tanpa employment aktif tetapi punya riwayat employment = karyawan sudah berhenti.
        // Tanpa baris employment sama sekali = mode legacy "tanpa cabang" (perilaku lama).
        // Baris currentEmployment yang ada (walau diterminasi) tidak dianggap berhenti di jalur
        // legacy: user tetap dibatasi ke cabang miliknya, bukan [] / semua cabang. Jalur strict
        // tetap menolak terminasi lewat isTerminatedEmployment().
        return $employee->currentEmployment === null && $employee->employments()->exists();
    }

    private function isTerminatedEmployment(Employment $employment): bool
    {
        if ($employment->termination_date !== null && ! $employment->termination_date->isFuture()) {
            return true;
        }

        return in_array(strtolower((string) ($employment->employment_status ?? '')), self::TERMINATED_EMPLOYMENT_STATUSES, true);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<int>  $branchIds
     * @return Builder<Model>
     */
    private function applyBranchIds(Builder $query, array $branchIds, string $modelClass): Builder
    {
        if ($modelClass === Employee::class) {
            return $query->whereHas('currentEmployment', fn (Builder $q) => $q->whereIn('branch_id', $branchIds));
        }

        return $query->whereIn('branch_id', $branchIds);
    }

    private function resolveLegacy(?User $user, ?int $requestedBranchId): ?int
    {
        if ($this->userCanViewAllBranches($user)) {
            return $requestedBranchId;
        }

        $employee = $user?->employee;

        // Karyawan dengan riwayat employment tanpa employment aktif tidak boleh jatuh ke
        // $requestedBranchId (unscoped). Fail closed 403 alih-alih membuka semua cabang.
        if ($employee !== null && $this->hasTerminatedEmployment($employee)) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }

        $userBranchId = $this->resolveUserBranchId($user);

        if ($userBranchId === null) {
            return $requestedBranchId;
        }

        return $userBranchId;
    }

    private function resolveStrict(?User $user, ?int $requestedBranchId): ?int
    {
        $employee = $user?->employee;

        if ($employee === null) {
            throw ApiErrorException::translated(403, 'assistant.no_employee', 'assistant.no_employee');
        }

        if ($employee->hasPermission('view_all_branches')) {
            return $requestedBranchId;
        }

        $ownBranchId = $employee->currentEmployment?->branch_id;

        if ($ownBranchId === null) {
            throw ApiErrorException::translated(403, 'assistant.no_active_employment', 'assistant.no_active_employment');
        }

        if ($requestedBranchId !== null && $requestedBranchId !== $ownBranchId) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }

        return $ownBranchId;
    }
}
