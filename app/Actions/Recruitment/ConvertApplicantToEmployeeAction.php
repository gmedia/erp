<?php

namespace App\Actions\Recruitment;

use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\JobVacancy;
use Illuminate\Support\Facades\DB;

/**
 * Mengonversi pelamar menjadi karyawan (T6D-PR1, #1391).
 *
 * - Idempoten: pelamar yang sudah dikonversi mengembalikan karyawan yang sudah ada.
 * - Pelamar tahap `rejected|withdrawn` tidak dapat dikonversi (422).
 * - Email yang sudah dipakai karyawan lain ditolak 422 (`employees.email` unik).
 * - Karyawan dibuat dengan kode `RCT-{id pelamar}` agar tidak bentrok dengan kode karyawan manual.
 *   Bila kode itu sudah dipakai, konversi ditolak 422 agar tidak menimpa data yang ada.
 * - Pelamar, karyawan, dan riwayat kerja dibuat dalam satu transaksi dengan kunci baris.
 */
class ConvertApplicantToEmployeeAction
{
    public function execute(JobApplicant $applicant): Employee
    {
        return DB::transaction(function () use ($applicant): Employee {
            /** @var JobApplicant $locked */
            $locked = JobApplicant::query()->whereKey($applicant->id)->lockForUpdate()->firstOrFail();

            if ($locked->converted_employee_id !== null) {
                return Employee::query()->findOrFail($locked->converted_employee_id);
            }

            if (in_array($locked->stage, [JobApplicant::STAGE_REJECTED, JobApplicant::STAGE_WITHDRAWN], true)) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_not_convertible',
                    'recruitment.applicant_not_convertible',
                );
            }

            if (Employee::query()->where('email', $locked->email)->exists()) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_email_taken',
                    'recruitment.applicant_email_taken',
                );
            }

            $employeeCode = 'RCT-' . $locked->id;

            if (Employee::query()->where('employee_id', $employeeCode)->exists()) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.applicant_employee_code_taken',
                    'recruitment.applicant_employee_code_taken',
                );
            }

            /** @var JobVacancy $vacancy */
            $vacancy = JobVacancy::query()->findOrFail($locked->job_vacancy_id);

            $employee = Employee::query()->create([
                'employee_id' => $employeeCode,
                'name' => $locked->name,
                'email' => $locked->email,
                'phone' => $locked->phone,
            ]);

            Employment::query()->create([
                'employee_id' => $employee->id,
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id ?? $vacancy->branch_id,
                'department_id' => $vacancy->department_id,
                'position_id' => $vacancy->position_id,
                'hire_date' => now()->toDateString(),
                'employment_status' => $vacancy->employment_type === 'internship' ? 'intern' : 'regular',
                'employment_type' => $vacancy->employment_type,
                'is_current' => true,
            ]);

            $locked->forceFill([
                'stage' => JobApplicant::STAGE_HIRED,
                'converted_employee_id' => $employee->id,
            ])->save();

            return $employee;
        });
    }
}
