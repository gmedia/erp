<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportTemplate;
use App\Models\User;

/**
 * Gerbang izin ekspor Coretax Bukti Potong PPh 21 karyawan (T3A-PR6, #1064; blueprint 1.5).
 *
 * Data bersumber dari gaji individu (UU PDP), sehingga selain izin Coretax biasa wajib
 * `hr_payroll.export_coretax` DAN `hr_payroll.view_sensitive`. Pengguna yang hanya memegang
 * `coretax_export` ditolak 403 `permission.denied`.
 */
final class CoretaxPayrollAccessGate
{
    /** @var list<string> */
    public const REQUIRED_PERMISSIONS = ['hr_payroll.export_coretax', 'hr_payroll.view_sensitive'];

    public static function isPayrollType(mixed $exportType): bool
    {
        return is_string($exportType) && in_array($exportType, CoretaxExportTemplate::BUPOT21_TYPES, true);
    }

    public function canAccessPayroll(?User $user): bool
    {
        $employee = $user?->employee;

        if ($employee === null) {
            return false;
        }

        return $employee->permissions()->whereIn('name', self::REQUIRED_PERMISSIONS)->count() === count(self::REQUIRED_PERMISSIONS);
    }

    /**
     * @throws ApiErrorException 403 bila jenis ekspor payroll dan izin tidak lengkap
     */
    public function authorize(?User $user, mixed $exportType): void
    {
        if (self::isPayrollType($exportType) && ! $this->canAccessPayroll($user)) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }
    }
}
