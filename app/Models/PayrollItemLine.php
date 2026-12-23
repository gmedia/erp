<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris rincian komponen pada slip gaji (T3A-PR5a, #1055).
 *
 * @property int $id
 * @property int $payroll_item_id
 * @property int|null $payroll_component_id
 * @property string $code
 * @property string $name
 * @property string $category
 * @property bool $is_taxable
 * @property string $amount
 *
 * @mixin \Eloquent
 */
class PayrollItemLine extends Model
{
    use BuildsAttributeCasts;

    public const CATEGORY_EARNING = 'earning';

    public const CATEGORY_ALLOWANCE = 'allowance';

    public const CATEGORY_DEDUCTION = 'deduction';

    public const CATEGORY_TAX = 'tax';

    public const CATEGORY_BPJS_EMPLOYER = 'bpjs_employer';

    public const CATEGORY_BPJS_EMPLOYEE = 'bpjs_employee';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'payroll_item_id',
        'payroll_component_id',
        'code',
        'name',
        'category',
        'is_taxable',
        'amount',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollItem::class, 'payroll_item_id');
    }

    /**
     * Null untuk baris yang dihitung sistem (lembur, BPJS, PPh 21, gross-up).
     *
     * @return BelongsTo<PayrollComponent, $this>
     */
    public function payrollComponent(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['payroll_item_id', 'payroll_component_id']),
            ...$this->booleanCasts(['is_taxable']),
            ...$this->decimalCasts(['amount']),
        ];
    }
}
