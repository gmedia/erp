<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dana kas kecil per cabang (T3B-PR1, #1036). `current_balance` diubah atomik lewat
 * PostPettyCashTransactionAction dan CancelPettyCashTransactionAction di bawah lockForUpdate.
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $gl_account_id
 * @property int|null $custodian_employee_id
 * @property string $currency
 * @property string $imprest_limit
 * @property string $current_balance
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class PettyCashFund extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['branch', 'glAccount', 'custodian'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'branch_id',
        'company_id',
        'gl_account_id',
        'custodian_employee_id',
        'currency',
        'imprest_limit',
        'current_balance',
        'is_active',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'gl_account_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'custodian_employee_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PettyCashTransaction::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['branch_id', 'company_id', 'gl_account_id', 'custodian_employee_id']),
            ...$this->booleanCasts(['is_active']),
            ...$this->decimalCasts(['imprest_limit', 'current_balance']),
        ];
    }
}
