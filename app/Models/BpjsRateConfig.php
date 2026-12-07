<?php

namespace App\Models;

use App\Models\Concerns\HasEffectiveDateRange;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tarif dan plafon BPJS per program dengan rentang berlaku (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property string $program jkn|jht|jp|jkm|jkk_very_low|jkk_low|jkk_medium|jkk_high|jkk_very_high
 * @property string $name
 * @property string $employer_rate_percent
 * @property string $employee_rate_percent
 * @property string|null $wage_cap
 * @property bool $employer_is_taxable_object
 * @property bool $employee_is_tax_deductible
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class BpjsRateConfig extends Model
{
    use HasEffectiveDateRange, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'program',
        'name',
        'employer_rate_percent',
        'employee_rate_percent',
        'wage_cap',
        'employer_is_taxable_object',
        'employee_is_tax_deductible',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'employer_rate_percent' => 'decimal:4',
        'employee_rate_percent' => 'decimal:4',
        'wage_cap' => 'decimal:2',
        'employer_is_taxable_object' => 'boolean',
        'employee_is_tax_deductible' => 'boolean',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];
}
