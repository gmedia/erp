<?php

namespace App\Actions\Hr;

use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\PayrollComponent;
use App\Services\Hr\PayrollItemCalculator;
use Illuminate\Support\Carbon;

/**
 * Menyalin gaji pada penempatan karyawan ke komponen gaji pokok yang dihitung payroll (#1949).
 *
 * - Belum punya komponen gaji pokok: dibuat mulai tanggal masuk.
 * - Gaji berubah: nilai baru berlaku sejak awal bulan ini dan nilai lama berakhir sehari sebelumnya. Payroll
 *   menjumlahkan semua komponen yang beririsan dengan bulannya, jadi pergantian di tengah bulan terbayar dua kali.
 * - Gaji tidak berubah atau dikosongkan: komponen yang ada dibiarkan, supaya menyunting data karyawan lain
 *   tidak menimpa gaji yang diatur lewat pengaturan penggajian.
 *
 * Panggil tepat setelah penempatan disimpan, karena perubahan gaji dibaca dari `wasChanged()`.
 */
class SyncBasicSalaryComponentAction
{
    public function execute(Employment $employment): void
    {
        $componentId = PayrollComponent::query()
            ->where('code', PayrollItemCalculator::BASIC_SALARY_CODE)
            ->value('id');

        if ($componentId === null || $employment->salary === null) {
            return;
        }

        $rows = EmployeeSalaryComponent::query()
            ->where('employee_id', $employment->employee_id)
            ->where('payroll_component_id', $componentId)
            ->orderBy('effective_from')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            $this->start($employment, $componentId, $employment->hire_date, null);

            return;
        }

        if (! $employment->wasRecentlyCreated && ! $employment->wasChanged('salary')) {
            return;
        }

        $month = now()->startOfMonth();
        $current = $rows->first(fn (EmployeeSalaryComponent $row): bool => $row->is_active
            && ($row->effective_to === null || $row->effective_to->gte($month)));

        if ($current === null) {
            $this->start($employment, $componentId, $month->max($employment->hire_date), null);
        } elseif ($current->effective_from->gte($month)) {
            $current->update(['amount' => $employment->salary]);
        } elseif (bccomp($current->amount, $employment->salary, 2) !== 0) {
            $endsAt = $current->effective_to;
            $current->update(['effective_to' => $month->copy()->subDay()]);
            $this->start($employment, $componentId, $month, $endsAt);
        }
    }

    private function start(Employment $employment, int $componentId, Carbon $from, ?Carbon $to): void
    {
        EmployeeSalaryComponent::query()->updateOrCreate(
            [
                'employee_id' => $employment->employee_id,
                'payroll_component_id' => $componentId,
                'effective_from' => $from->toDateString(),
            ],
            ['amount' => $employment->salary, 'effective_to' => $to?->toDateString(), 'is_active' => true],
        );
    }
}
