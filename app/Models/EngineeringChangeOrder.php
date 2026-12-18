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
 * Engineering Change Order / PLM (T9B-PR5, #1677).
 *
 * Menghubungkan versi BOM sumber ke versi target dan menerapkan transisi versi
 * aktif secara atomik saat `apply`. Status workflow: draft, submitted, approved,
 * applied, rejected.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $eco_number
 * @property int $bom_header_id
 * @property int|null $source_bom_version_id
 * @property int $target_bom_version_id
 * @property string $title
 * @property string $change_reason
 * @property string|null $impact_summary
 * @property Carbon $effective_date
 * @property string $in_flight_wo_policy
 * @property string $status
 * @property int|null $requested_by
 * @property int|null $approved_by
 * @property int|null $applied_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $applied_at
 * @property string|null $rejection_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read BomHeader $bomHeader
 * @property-read BomVersion|null $sourceVersion
 * @property-read BomVersion $targetVersion
 * @property-read Collection<int, EngineeringChangeOrderImpact> $impacts
 * @property-read User|null $requester
 * @property-read User|null $approver
 */
class EngineeringChangeOrder extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REJECTED = 'rejected';

    public const CHANGE_REASON_COST_REDUCTION = 'cost_reduction';

    public const CHANGE_REASON_QUALITY_FIX = 'quality_fix';

    public const CHANGE_REASON_MATERIAL_SUBSTITUTION = 'material_substitution';

    public const CHANGE_REASON_REGULATORY = 'regulatory';

    public const CHANGE_REASON_PROCESS_YIELD = 'process_yield';

    /**
     * @var list<string>
     */
    public const CHANGE_REASONS = [
        self::CHANGE_REASON_COST_REDUCTION,
        self::CHANGE_REASON_QUALITY_FIX,
        self::CHANGE_REASON_MATERIAL_SUBSTITUTION,
        self::CHANGE_REASON_REGULATORY,
        self::CHANGE_REASON_PROCESS_YIELD,
    ];

    public const POLICY_KEEP_SNAPSHOT = 'keep_snapshot';

    public const POLICY_HOLD_FOR_REVIEW = 'hold_for_review';

    /**
     * @var list<string>
     */
    public const IN_FLIGHT_WO_POLICIES = [
        self::POLICY_KEEP_SNAPSHOT,
        self::POLICY_HOLD_FOR_REVIEW,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'eco_number',
        'bom_header_id',
        'source_bom_version_id',
        'target_bom_version_id',
        'title',
        'change_reason',
        'impact_summary',
        'effective_date',
        'in_flight_wo_policy',
        'status',
        'requested_by',
        'approved_by',
        'applied_by',
        'approved_at',
        'applied_at',
        'rejection_reason',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'bom_header_id' => 'integer',
        'source_bom_version_id' => 'integer',
        'target_bom_version_id' => 'integer',
        'requested_by' => 'integer',
        'approved_by' => 'integer',
        'applied_by' => 'integer',
        'effective_date' => 'date',
        'approved_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<BomHeader, $this>
     */
    public function bomHeader(): BelongsTo
    {
        return $this->belongsTo(BomHeader::class, 'bom_header_id');
    }

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function sourceVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class, 'source_bom_version_id');
    }

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function targetVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class, 'target_bom_version_id');
    }

    /**
     * @return HasMany<EngineeringChangeOrderImpact, $this>
     */
    public function impacts(): HasMany
    {
        return $this->hasMany(EngineeringChangeOrderImpact::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
