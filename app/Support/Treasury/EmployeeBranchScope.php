<?php

namespace App\Support\Treasury;

use App\Exceptions\ApiErrorException;
use App\Models\Employment;

/**
 * Cakupan cabang/perusahaan karyawan untuk dokumen Treasury (T3B-PR2, #1049).
 *
 * Tabel `employees` tidak lagi memiliki branch_id/company_id (dipindah ke `employments`).
 * Dokumen uang muka dan klaim memakai baris employment yang sedang berjalan (is_current).
 * Tanpa baris itu, dokumen tidak punya cabang yang sah; karena itu fail-closed dengan 422.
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
}
