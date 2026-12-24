<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Slip gaji satu karyawan pada satu payroll run (T3A-PR5a, #1055).
 *
 * Seluruh nominal gaji/pajak/BPJS dan identitas (NIK, NPWP, bank) DIKECUALIKAN dari activity_log
 * (UU PDP). Snapshot identitas disimpan masked.
 *
 * @property int $id
 * @property string $ulid
 * @property int $payroll_run_id
 * @property int $employee_id
 * @property int $branch_id
 * @property int|null $department_id
 * @property int|null $company_id
 * @property string $ptkp_status
 * @property string|null $ter_category
 * @property string $tax_calculation_method
 * @property string|null $npwp_masked
 * @property string|null $nik_masked
 * @property string|null $bank_name
 * @property string|null $bank_account_holder
 * @property string|null $bank_account_last4
 * @property string $base_salary
 * @property string $taxable_allowances
 * @property string $non_taxable_allowances
 * @property string $overtime_amount
 * @property string $thr_bonus_amount
 * @property string $gross_income
 * @property string $bpjs_jkk_employer
 * @property string $bpjs_jkm_employer
 * @property string $bpjs_jkn_employer
 * @property string $bpjs_jht_employer
 * @property string $bpjs_jp_employer
 * @property string $bpjs_jkn_employee
 * @property string $bpjs_jht_employee
 * @property string $bpjs_jp_employee
 * @property string $pph21_amount
 * @property string $gross_up_allowance
 * @property string $other_deductions
 * @property string $net_pay
 * @property string $unpaid_leave_days
 * @property string $overtime_hours
 * @property int|null $coretax_export_batch_id
 * @property string $coretax_export_status
 * @property-read PayrollRun|null $run
 * @property-read Employee|null $employee
 * @property-read Collection<int, PayrollItemLine> $lines
 *
 * @mixin \Eloquent
 */
class PayrollItem extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    /** Status ekspor Coretax item: belum diekspor / sudah masuk batch bupot PPh 21 yang selesai. */
    public const CORETAX_PENDING = 'pending';

    public const CORETAX_EXPORTED = 'exported';

    /** Kolom nominal (decimal 18,2). */
    public const MONEY_FIELDS = [
        'base_salary',
        'taxable_allowances',
        'non_taxable_allowances',
        'overtime_amount',
        'thr_bonus_amount',
        'gross_income',
        'bpjs_jkk_employer',
        'bpjs_jkm_employer',
        'bpjs_jkn_employer',
        'bpjs_jht_employer',
        'bpjs_jp_employer',
        'bpjs_jkn_employee',
        'bpjs_jht_employee',
        'bpjs_jp_employee',
        'pph21_amount',
        'gross_up_allowance',
        'other_deductions',
        'net_pay',
    ];

    /** Kolom identitas/snapshot pajak dan bank. */
    public const IDENTITY_FIELDS = [
        'ptkp_status',
        'ter_category',
        'tax_calculation_method',
        'npwp_masked',
        'nik_masked',
        'bank_name',
        'bank_account_holder',
        'bank_account_last4',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'payroll_run_id',
        'employee_id',
        'branch_id',
        'department_id',
        'company_id',
        ...self::IDENTITY_FIELDS,
        ...self::MONEY_FIELDS,
        'unpaid_leave_days',
        'overtime_hours',
        'coretax_export_batch_id',
        'coretax_export_status',
    ];

    /**
     * @return BelongsTo<PayrollRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return HasMany<PayrollItemLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PayrollItemLine::class);
    }

    /**
     * Mengecualikan seluruh nominal gaji/pajak/BPJS dan identitas dari activity_log (UU PDP).
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        return [
            ...self::defaultAuditExcludedAttributes(),
            ...self::MONEY_FIELDS,
            ...self::IDENTITY_FIELDS,
            'unpaid_leave_days',
            'overtime_hours',
        ];
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['payroll_run_id', 'employee_id', 'branch_id', 'department_id', 'company_id', 'coretax_export_batch_id']),
            ...$this->decimalCasts(self::MONEY_FIELDS),
            ...$this->decimalCasts(['unpaid_leave_days', 'overtime_hours']),
        ];
    }
}
