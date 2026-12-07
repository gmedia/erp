<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Carbon\Carbon;
use Database\Factories\OvertimeRateConfigFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Lapisan pengali lembur PP 35/2021 per tipe hari dan tier jam (T3A-PR3b, #1044).
 *
 * @property int $id
 * @property string $ulid
 * @property string $day_type
 * @property int $hour_tier_from
 * @property int|null $hour_tier_to
 * @property string $multiplier
 * @property int $hourly_divisor
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 *
 * @method static \Database\Factories\OvertimeRateConfigFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OvertimeRateConfig extends Model
{
    /** @use HasFactory<OvertimeRateConfigFactory> */
    use HasFactory;
    use HasPublicUlid;

    public const DAY_TYPE_WORKDAY = 'workday';

    public const DAY_TYPE_WEEKEND_5DAY = 'weekend_5day';

    public const DAY_TYPE_WEEKEND_6DAY = 'weekend_6day';

    public const DAY_TYPE_HOLIDAY = 'holiday';

    /**
     * @var list<string>
     */
    public const DAY_TYPES = [
        self::DAY_TYPE_WORKDAY,
        self::DAY_TYPE_WEEKEND_5DAY,
        self::DAY_TYPE_WEEKEND_6DAY,
        self::DAY_TYPE_HOLIDAY,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'day_type',
        'hour_tier_from',
        'hour_tier_to',
        'multiplier',
        'hourly_divisor',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'hour_tier_from' => 'integer',
        'hour_tier_to' => 'integer',
        'multiplier' => 'string',
        'hourly_divisor' => 'integer',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];
}
