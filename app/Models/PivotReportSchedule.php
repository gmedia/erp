<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Jadwal pengiriman laporan pivot BI (T8B-BI1, #1648).
 *
 * Konfigurasi tanggal memakai `date_window` relatif terhadap Asia/Jakarta (WIB), bukan tanggal
 * absolut, sehingga jadwal tetap relevan setiap periode. `recipient_user_ids` dibatasi maksimal
 * 25 pengguna dalam perusahaan yang sama dan diverifikasi ulang saat eksekusi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $pivot_report_definition_id
 * @property int $owner_user_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $frequency
 * @property int $run_hour_wib
 * @property int|null $day_of_week
 * @property int|null $day_of_month
 * @property string $date_window
 * @property string $export_format
 * @property list<string> $delivery_channels
 * @property list<int> $recipient_user_ids
 * @property bool $is_active
 * @property Carbon|null $next_run_at
 * @property Carbon|null $last_run_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read PivotReportDefinition $definition
 * @property-read User $owner
 * @property-read Branch|null $branch
 * @property-read Collection<int, PivotReportDelivery> $deliveries
 *
 * @mixin \Eloquent
 */
class PivotReportSchedule extends Model
{
    use AssignsCompanyId;
    use HasPublicUlid;

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FORMAT_CSV = 'csv';

    public const FORMAT_XLSX = 'xlsx';

    public const CHANNEL_IN_APP = 'in_app';

    public const CHANNEL_EMAIL = 'email';

    public const WINDOW_YESTERDAY = 'yesterday';

    public const WINDOW_LAST_7_DAYS = 'last_7_days';

    public const WINDOW_LAST_30_DAYS = 'last_30_days';

    public const WINDOW_MONTH_TO_DATE = 'month_to_date';

    public const WINDOW_PREVIOUS_MONTH = 'previous_month';

    public const WINDOW_QUARTER_TO_DATE = 'quarter_to_date';

    /**
     * @var list<string>
     */
    public const FREQUENCIES = [
        self::FREQUENCY_DAILY,
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
    ];

    /**
     * @var list<string>
     */
    public const DATE_WINDOWS = [
        self::WINDOW_YESTERDAY,
        self::WINDOW_LAST_7_DAYS,
        self::WINDOW_LAST_30_DAYS,
        self::WINDOW_MONTH_TO_DATE,
        self::WINDOW_PREVIOUS_MONTH,
        self::WINDOW_QUARTER_TO_DATE,
    ];

    /**
     * @var list<string>
     */
    public const EXPORT_FORMATS = [
        self::FORMAT_CSV,
        self::FORMAT_XLSX,
    ];

    /**
     * @var list<string>
     */
    public const DELIVERY_CHANNELS = [
        self::CHANNEL_IN_APP,
        self::CHANNEL_EMAIL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'pivot_report_definition_id',
        'owner_user_id',
        'branch_id',
        'name',
        'frequency',
        'run_hour_wib',
        'day_of_week',
        'day_of_month',
        'date_window',
        'export_format',
        'delivery_channels',
        'recipient_user_ids',
        'is_active',
        'next_run_at',
        'last_run_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'pivot_report_definition_id' => 'integer',
        'owner_user_id' => 'integer',
        'branch_id' => 'integer',
        'run_hour_wib' => 'integer',
        'day_of_week' => 'integer',
        'day_of_month' => 'integer',
        'delivery_channels' => 'array',
        'recipient_user_ids' => 'array',
        'is_active' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PivotReportDefinition, $this>
     */
    public function definition(): BelongsTo
    {
        return $this->belongsTo(PivotReportDefinition::class, 'pivot_report_definition_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<PivotReportDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(PivotReportDelivery::class);
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
