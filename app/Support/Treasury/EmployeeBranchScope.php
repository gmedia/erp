<?php

namespace App\Support\Treasury;

use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\Employment;

/**
 * Cakupan cabang/perusahaan karyawan untuk dokumen Treasury (T3B-PR2, #1049).
 *
 * Tabel `employees` tidak lagi memiliki branch_id/company_id (dipindah ke `employments`).
 * Dokumen uang muka dan klaim memakai baris employment yang sedang berjalan (is_current).
 * Tanpa baris itu, dokumen tidak punya cabang yang sah; karena itu fail-closed dengan 422.
 *
 * Satu-satunya tempat pemeriksaan cakupan karyawan & uang muka yang dipakai bersama oleh
 * CashAdvanceController, ExpenseClaimController, dan EmployeeSelfServiceController.
 */
final class EmployeeBranchScope
{
    public static function currentEmploymentOrFail(int $employeeId): Employment
    {
        $employment = Employment::query()
            ->where('employee_id', $employeeId)
            ->where('is_current', true)
            ->first();

        if ($employment === null || $employment->branch_id === null) {
            throw ApiErrorException::translated(
                422,
                'treasury.employee_branch_missing',
                'treasury.employee_branch_missing',
            );
        }

        return $employment;
    }

    /**
     * Perusahaan dokumen mengikuti penempatan karyawan, dengan fallback ke perusahaan cabang.
     * Null tetap null (tidak pernah menjadi 0) agar resolver kurs/penomoran memperlakukannya sebagai "tanpa perusahaan" (B7).
     */
    public static function companyIdOf(Employment $employment): ?int
    {
        /** @var int|string|null $employmentCompanyId */
        $employmentCompanyId = $employment->company_id;

        if ($employmentCompanyId !== null) {
            return (int) $employmentCompanyId;
        }

        /** @var int|string|null $branchCompanyId */
        $branchCompanyId = $employment->branch?->company_id;

        return $branchCompanyId !== null ? (int) $branchCompanyId : null;
    }

    /**
     * Cabang karyawan (employment is_current), atau null bila tidak ada. Input non-skalar/bool dianggap null.
     */
    public static function currentBranchIdOf(mixed $employeeId): ?int
    {
        if (! self::isIntLike($employeeId)) {
            return null;
        }

        $branchId = Employment::query()
            ->where('employee_id', (int) $employeeId)
            ->where('is_current', true)
            ->value('branch_id');

        return $branchId !== null ? (int) $branchId : null;
    }

    /**
     * Perusahaan penempatan karyawan saat ini (employment is_current; fallback perusahaan cabang).
     * Null bila input bukan angka atau karyawan tidak punya penempatan; caller memperlakukan null sebagai "tidak terbukti milik perusahaan lain".
     */
    public static function currentCompanyIdOf(mixed $employeeId): ?int
    {
        if (! self::isIntLike($employeeId)) {
            return null;
        }

        $employment = Employment::query()
            ->with('branch')
            ->where('employee_id', (int) $employeeId)
            ->where('is_current', true)
            ->first();

        return $employment !== null ? self::companyIdOf($employment) : null;
    }

    /**
     * Perusahaan pemilik uang muka yang dirujuk payload; null bila id tidak valid / tidak ditemukan.
     */
    public static function cashAdvanceCompanyIdOf(mixed $cashAdvanceId): ?int
    {
        if (! self::isIntLike($cashAdvanceId)) {
            return null;
        }

        $companyId = CashAdvance::query()->whereKey((int) $cashAdvanceId)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }

    /**
     * Karyawan target harus berada di cabang yang diizinkan sebelum validasi (anti-oracle).
     * Dipakai bersama oleh CashAdvanceController dan ExpenseClaimController (refactor CPD).
     *
     * @param  callable(?int, ?int): void  $ensureRecordInAllowedBranch  Pemeriksa cakupan milik controller (recordBranch, allowedBranch).
     * @param  callable(): ?int  $resolveAllowedBranch  Cabang yang diizinkan untuk pengguna saat ini.
     */
    public static function ensureEmployeeInAllowedBranch(mixed $employeeId, callable $ensureRecordInAllowedBranch, callable $resolveAllowedBranch): void
    {
        if (! self::isIntLike($employeeId)) {
            return;
        }

        $ensureRecordInAllowedBranch(self::currentBranchIdOf($employeeId), $resolveAllowedBranch());
    }

    /**
     * Uang muka yang dirujuk klaim harus milik karyawan dan cabang yang sama (B8).
     * Dipanggil SEBELUM validasi: uang muka lintas cabang/karyawan dijawab 404, bukan 422 (anti-oracle).
     */
    public static function ensureCashAdvanceOwnedOrFail(mixed $cashAdvanceId, ?int $employeeId, ?int $allowedBranchId): void
    {
        if (! self::isIntLike($cashAdvanceId)) {
            return;
        }

        $advance = CashAdvance::query()->find((int) $cashAdvanceId);

        if ($advance === null) {
            return;
        }

        $sameEmployee = $employeeId === null || (int) $advance->employee_id === $employeeId;
        $sameBranch = $allowedBranchId === null || (int) $advance->branch_id === $allowedBranchId;

        if (! $sameEmployee || ! $sameBranch) {
            throw ApiErrorException::translated(404, 'treasury.not_found', 'treasury.not_found');
        }
    }

    /**
     * Cakupan cabang untuk satu uang muka: 404 bila cabangnya di luar cabang yang diizinkan.
     * Dipakai bersama oleh CashAdvanceController dan ExpenseClaimController (refactor CPD).
     *
     * @param  callable(?int, ?int): void  $ensureRecordInAllowedBranch  Pemeriksa cakupan milik controller.
     * @param  callable(): ?int  $resolveAllowedBranch  Cabang yang diizinkan untuk pengguna saat ini.
     */
    public static function ensureCashAdvanceInAllowedScope(CashAdvance $advance, callable $ensureRecordInAllowedBranch, callable $resolveAllowedBranch): void
    {
        $ensureRecordInAllowedBranch((int) $advance->branch_id, $resolveAllowedBranch());
    }

    /**
     * Angka bulat non-bool dalam bentuk skalar (int atau string numerik). Array/objek/bool ditolak agar aman.
     */
    private static function isIntLike(mixed $value): bool
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value);
    }
}
