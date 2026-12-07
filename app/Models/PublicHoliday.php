<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\PublicHolidayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hari libur. `branch_id = null` berarti libur nasional (berlaku semua cabang).
 *
 * @property int $id
 * @property string $ulid
 * @property Carbon $holiday_date
 * @property string $name
 * @property int|null $branch_id
 * @property int|null $company_id
 * @property bool $is_national
 * @property bool $is_cuti_bersama
 * @property string|null $notes
 * @property-read Branch|null $branch
 *
 * @method static \Database\Factories\PublicHolidayFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class PublicHoliday extends Model
{
    /** @use HasFactory<PublicHolidayFactory> */
    use HasFactory;

    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'holiday_date',
        'name',
        'branch_id',
        'company_id',
        'is_national',
        'is_cuti_bersama',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'holiday_date' => 'date',
        'is_national' => 'boolean',
        'is_cuti_bersama' => 'boolean',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
