<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ShiftPatternFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pola rotasi shift (T6D-PR5, #1395). `pattern` = array hari `{day, work_shift_id|null, is_off}`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property int $cycle_days
 * @property array<int, array{day: int, work_shift_id: int|null, is_off: bool}> $pattern
 * @property bool $is_active
 *
 * @method static \Database\Factories\ShiftPatternFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ShiftPattern extends Model
{
    /** @use HasFactory<ShiftPatternFactory> */
    use HasFactory;

    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'name',
        'cycle_days',
        'pattern',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'cycle_days' => 'integer',
        'pattern' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<ShiftRotation, $this>
     */
    public function rotations(): HasMany
    {
        return $this->hasMany(ShiftRotation::class);
    }
}
