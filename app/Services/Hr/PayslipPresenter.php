<?php

namespace App\Services\Hr;

use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Support\Privacy\PiiMasker;

/**
 * Bentuk respons slip gaji (T3A-PR5a, #1055). Identitas dan rekening selalu masked kecuali
 * pemanggil boleh melihat data sensitif (`hr_payroll.view_sensitive`); karyawan (ESS) tidak pernah
 * menerima nilai penuh lewat jalur ini.
 */
final class PayslipPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function item(PayrollItem $item, bool $revealSensitive, bool $withLines = false): array
    {
        $data = [
            'id' => $item->id,
            'ulid' => $item->ulid,
            'payroll_run_id' => $item->payroll_run_id,
            'employee_id' => $item->employee_id,
            'employee_name' => $item->relationLoaded('employee') ? $item->employee?->name : null,
            'branch_id' => $item->branch_id,
            'department_id' => $item->department_id,
            'ptkp_status' => $item->ptkp_status,
            'ter_category' => $item->ter_category,
            'tax_calculation_method' => $item->tax_calculation_method,
            'bank_name' => $item->bank_name,
            'bank_account_holder' => $item->bank_account_holder,
            'unpaid_leave_days' => $item->unpaid_leave_days,
            'overtime_hours' => $item->overtime_hours,
            'coretax_export_status' => $item->coretax_export_status,
        ];

        foreach (PayrollItem::MONEY_FIELDS as $field) {
            $data[$field] = $item->getAttribute($field);
        }

        $sensitive = $revealSensitive ? self::sensitive($item) : null;

        $data['nik'] = $sensitive['nik'] ?? PiiMasker::mask($item->nik_masked !== null ? substr($item->nik_masked, -4) : null);
        $data['npwp'] = $sensitive['npwp'] ?? PiiMasker::mask($item->npwp_masked !== null ? substr($item->npwp_masked, -4) : null);
        $data['bank_account_number'] = $sensitive['bank_account_number']
            ?? PiiMasker::mask($item->bank_account_last4, 10);

        if ($withLines) {
            $data['lines'] = $item->lines->map(fn ($line): array => [
                'code' => $line->code,
                'name' => $line->name,
                'category' => $line->category,
                'is_taxable' => $line->is_taxable,
                'amount' => $line->amount,
            ])->values()->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(PayrollRun $run): array
    {
        return [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'document_number' => $run->document_number,
            'branch_id' => $run->branch_id,
            'company_id' => $run->company_id,
            'period_year' => $run->period_year,
            'period_month' => $run->period_month,
            'run_type' => $run->run_type,
            'status' => $run->status,
        ];
    }

    /**
     * @return array{nik: string|null, npwp: string|null, bank_account_number: string|null}
     */
    private static function sensitive(PayrollItem $item): array
    {
        $profile = $item->employee?->hrProfile;

        return [
            'nik' => $profile?->nik_encrypted,
            'npwp' => $profile?->npwp_16_encrypted,
            'bank_account_number' => $profile?->bank_account_number_encrypted,
        ];
    }
}
