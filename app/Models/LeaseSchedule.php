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
 * Jadwal amortisasi liabilitas sewa dan penyusutan ROU per periode (T9A-PR6, #1675).
 *
 * Menyimpan kolom mata uang kontrak dan mata uang fungsional secara terpisah.
 * URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $lease_contract_id
 * @property int $company_id
 * @property int $contract_version
 * @property int $period_number
 * @property Carbon $due_date
 * @property string $opening_liability
 * @property string $payment_amount
 * @property string $interest_amount
 * @property string $principal_reduction
 * @property string $closing_liability
 * @property string $rou_depreciation_amount
 * @property string $closing_rou_nbv
 * @property string $payment_functional
 * @property string $interest_functional
 * @property string $principal_functional
 * @property string $rou_depreciation_functional
 * @property string $closing_rou_nbv_functional
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read LeaseContract $contract
 * @property-read Collection<int, LeaseScheduleJournal> $journals
 *
 * @mixin \Eloquent
 */
class LeaseSchedule extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_POSTED = 'posted';

    public const STATUS_SUPERSEDED = 'superseded';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_POSTED,
        self::STATUS_SUPERSEDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'lease_contract_id',
        'company_id',
        'contract_version',
        'period_number',
        'due_date',
        'opening_liability',
        'payment_amount',
        'interest_amount',
        'principal_reduction',
        'closing_liability',
        'rou_depreciation_amount',
        'closing_rou_nbv',
        'payment_functional',
        'interest_functional',
        'principal_functional',
        'rou_depreciation_functional',
        'closing_rou_nbv_functional',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'contract_version' => 1,
        'status' => self::STATUS_SCHEDULED,
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'lease_contract_id' => 'integer',
        'company_id' => 'integer',
        'contract_version' => 'integer',
        'period_number' => 'integer',
        'due_date' => 'date',
        'opening_liability' => 'decimal:2',
        'payment_amount' => 'decimal:2',
        'interest_amount' => 'decimal:2',
        'principal_reduction' => 'decimal:2',
        'closing_liability' => 'decimal:2',
        'rou_depreciation_amount' => 'decimal:2',
        'closing_rou_nbv' => 'decimal:2',
        'payment_functional' => 'decimal:2',
        'interest_functional' => 'decimal:2',
        'principal_functional' => 'decimal:2',
        'rou_depreciation_functional' => 'decimal:2',
        'closing_rou_nbv_functional' => 'decimal:2',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(LeaseContract::class, 'lease_contract_id');
    }

    /**
     * @return HasMany<LeaseScheduleJournal, $this>
     */
    public function journals(): HasMany
    {
        return $this->hasMany(LeaseScheduleJournal::class, 'lease_schedule_id');
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
