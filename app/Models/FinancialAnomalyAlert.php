<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Temuan Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 *
 * URL publik memakai ULID (`ulid`); PK bigint tetap untuk FK dan relasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $book_code
 * @property string $rule_code
 * @property string $severity
 * @property string $status
 * @property string $subject_type
 * @property int $subject_id
 * @property string|null $subject_reference
 * @property string $summary
 * @property array<string, mixed>|null $evidence_json
 * @property Carbon $detected_at
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $resolution_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read User|null $resolvedBy
 */
class FinancialAnomalyAlert extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const BOOK_STATUTORY = 'STATUTORY';

    public const RULE_DUPLICATE_SUPPLIER_BILL = 'DUPLICATE_SUPPLIER_BILL';

    public const RULE_OFF_HOURS_MANUAL_JOURNAL = 'OFF_HOURS_MANUAL_JOURNAL';

    public const RULE_UNIT_PRICE_SPIKE = 'UNIT_PRICE_SPIKE';

    public const RULE_SPLIT_PAYMENT_THRESHOLD = 'SPLIT_PAYMENT_THRESHOLD';

    /**
     * @var list<string>
     */
    public const RULES = [
        self::RULE_DUPLICATE_SUPPLIER_BILL,
        self::RULE_OFF_HOURS_MANUAL_JOURNAL,
        self::RULE_UNIT_PRICE_SPIKE,
        self::RULE_SPLIT_PAYMENT_THRESHOLD,
    ];

    public const SEVERITY_LOW = 'low';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_CRITICAL = 'critical';

    /**
     * @var list<string>
     */
    public const SEVERITIES = [
        self::SEVERITY_LOW,
        self::SEVERITY_MEDIUM,
        self::SEVERITY_HIGH,
        self::SEVERITY_CRITICAL,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_RESOLVED,
        self::STATUS_DISMISSED,
    ];

    /**
     * @var list<string>
     */
    public const RESOLVABLE_STATUSES = [
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_RESOLVED,
        self::STATUS_DISMISSED,
    ];

    /**
     * @var list<string>
     */
    public const CLOSED_STATUSES = [
        self::STATUS_RESOLVED,
        self::STATUS_DISMISSED,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => self::BOOK_STATUTORY,
        'status' => self::STATUS_OPEN,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'book_code',
        'rule_code',
        'severity',
        'status',
        'subject_type',
        'subject_id',
        'subject_reference',
        'summary',
        'evidence_json',
        'detected_at',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'subject_id' => 'integer',
        'evidence_json' => 'array',
        'detected_at' => 'datetime',
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
