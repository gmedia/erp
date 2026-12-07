<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Nilai komponen gaji per karyawan dengan rentang berlaku (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property int $employee_id
 * @property int $payroll_component_id
 * @property string $amount
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 * @property string|null $notes
 *
 * @mixin \Eloquent
 */
class EmployeeSalaryComponent extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'employee_id',
        'payroll_component_id',
        'amount',
        'effective_from',
        'effective_to',
        'is_active',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'employee_id' => 'integer',
        'payroll_component_id' => 'integer',
        'amount' => 'decimal:2',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<PayrollComponent, $this>
     */
    public function payrollComponent(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class);
    }
}
