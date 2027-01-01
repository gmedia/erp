<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Support\Privacy\PersonalDataRequestSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Register insiden kebocoran data pribadi dengan pelacakan tenggat 72 jam (#2282).
 *
 * Hanya menyimpan metadata insiden non-PII (kategori data, jumlah perkiraan, kronologi umum, tindakan mitigasi, dan
 * referensi pemberitahuan). Nomor identitas, data mentah yang bocor, dan kontak subjek tidak boleh disimpan di sini.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $incident_number
 * @property string $title
 * @property string $severity
 * @property string $status
 * @property Carbon $detected_at
 * @property Carbon $deadline_at
 * @property list<string> $affected_data_categories
 * @property int|null $estimated_affected_count
 * @property string $summary
 * @property string|null $containment_actions
 * @property Carbon|null $authority_notified_at
 * @property Carbon|null $subjects_notified_at
 * @property string|null $notification_reference
 * @property int|null $reported_by_user_id
 * @property int|null $closed_by_user_id
 * @property int|null $close_approved_by_user_id
 * @property Carbon|null $closed_at
 * @property string|null $closure_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read User|null $reporter
 * @property-read User|null $closer
 * @property-read User|null $closeApprover
 */
class PersonalDataIncident extends Model
{
    use HasPublicUlid;

    public const SEVERITY_LOW = 'low';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_CRITICAL = 'critical';

    /** @var list<string> */
    public const SEVERITIES = [
        self::SEVERITY_LOW,
        self::SEVERITY_MEDIUM,
        self::SEVERITY_HIGH,
        self::SEVERITY_CRITICAL,
    ];

    public const STATUS_DETECTED = 'detected';

    public const STATUS_ASSESSING = 'assessing';

    public const STATUS_NOTIFIED = 'notified';

    public const STATUS_CLOSED = 'closed';

    /** @var list<string> */
    public const OPEN_STATUSES = [
        self::STATUS_DETECTED,
        self::STATUS_ASSESSING,
        self::STATUS_NOTIFIED,
    ];

    /** @var list<string> */
    public const STATUSES = [...self::OPEN_STATUSES, self::STATUS_CLOSED];

    /** @var list<string> */
    public const DATA_CATEGORIES = [
        'identity',
        'contact',
        'financial',
        'employment',
        'transaction',
        'credentials',
        'location',
        'other',
    ];

    /** @var list<string> */
    public const DEADLINE_STATES = ['on_track', 'approaching', 'overdue'];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = [
        'branch:id,name',
        'reporter:id,name',
        'closer:id,name',
        'closeApprover:id,name',
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'incident_number',
        'title',
        'severity',
        'status',
        'detected_at',
        'deadline_at',
        'affected_data_categories',
        'estimated_affected_count',
        'summary',
        'containment_actions',
        'authority_notified_at',
        'subjects_notified_at',
        'notification_reference',
        'reported_by_user_id',
        'closed_by_user_id',
        'close_approved_by_user_id',
        'closed_at',
        'closure_notes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'detected_at' => 'datetime',
        'deadline_at' => 'datetime',
        'affected_data_categories' => 'array',
        'estimated_affected_count' => 'integer',
        'authority_notified_at' => 'datetime',
        'subjects_notified_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->status !== self::STATUS_CLOSED;
    }

    public function isClosePending(): bool
    {
        return $this->status === self::STATUS_NOTIFIED && $this->closed_by_user_id !== null;
    }

    public function remainingSeconds(): ?int
    {
        if (! $this->isOpen()) {
            return null;
        }

        return (int) now()->diffInSeconds($this->deadline_at, false);
    }

    public function remainingHours(): ?float
    {
        $seconds = $this->remainingSeconds();

        return $seconds === null ? null : round($seconds / 3600, 1);
    }

    /**
     * `overdue` (< 0), `approaching` (0..24 jam), `on_track` (> 24 jam), atau null bila sudah ditutup.
     */
    public function deadlineState(): ?string
    {
        $seconds = $this->remainingSeconds();

        if ($seconds === null) {
            return null;
        }

        return match (true) {
            $seconds < 0 => 'overdue',
            $seconds <= PersonalDataRequestSettings::DUE_SOON_HOURS * 3600 => 'approaching',
            default => 'on_track',
        };
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInDeadlineState(Builder $query, string $state): void
    {
        $query->where('status', '!=', self::STATUS_CLOSED);
        $now = now();
        $approaching = $now->copy()->addHours(PersonalDataRequestSettings::DUE_SOON_HOURS);

        match ($state) {
            'overdue' => $query->where('deadline_at', '<', $now),
            'approaching' => $query->where('deadline_at', '>=', $now)->where('deadline_at', '<=', $approaching),
            default => $query->where('deadline_at', '>', $approaching),
        };
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function closeApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'close_approved_by_user_id');
    }

    /** Entitas baru: hanya ULID yang diterima di URL. */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
