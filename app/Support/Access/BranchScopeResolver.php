<?php

namespace App\Support\Access;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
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
     * @return int|null null = unscoped (semua cabang); int = cabang yang dipaksa/diizinkan
     *
     * @throws ApiErrorException hanya bila $strict = true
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
        $query = Branch::query()->where('company_id', $companyId);

        if (! $this->userCanViewAllBranches($user)) {
            $ownBranchId = $this->resolveUserBranchId($user);

            if ($ownBranchId !== null) {
                $query->whereKey($ownBranchId);
            }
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

        $inCompany = Branch::query()->whereKey($branchId)->where('company_id', $companyId)->exists();

        if (! $inCompany) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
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
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function applyScope(Builder $query, ?int $branchId, string $modelClass): Builder
    {
        if ($branchId === null) {
            return $query;
        }

        if ($modelClass === Employee::class) {
            return $query->whereHas('currentEmployment', fn (Builder $q) => $q->where('branch_id', $branchId));
        }

        return $query->where('branch_id', $branchId);
    }

    private function resolveLegacy(?User $user, ?int $requestedBranchId): ?int
    {
        if ($this->userCanViewAllBranches($user)) {
            return $requestedBranchId;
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
