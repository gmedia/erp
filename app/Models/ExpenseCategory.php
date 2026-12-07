<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kategori beban untuk kas kecil dan klaim beban (T3B-PR1, #1036).
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property int|null $default_account_id
 * @property bool $requires_receipt
 * @property string|null $max_amount_per_claim
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class ExpenseCategory extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'default_account_id',
        'requires_receipt',
        'max_amount_per_claim',
        'is_active',
    ];

    public function defaultAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'default_account_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['default_account_id']),
            ...$this->booleanCasts(['requires_receipt', 'is_active']),
            ...$this->decimalCasts(['max_amount_per_claim']),
        ];
    }
}
