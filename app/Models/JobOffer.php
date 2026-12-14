<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Penawaran kerja kepada pelamar (T6D-PR1, #1391).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $job_applicant_id
 * @property int|null $position_id
 * @property string $salary
 * @property string $status
 * @property Carbon|null $offered_at
 * @property Carbon|null $responded_at
 * @property string|null $notes
 */
class JobOffer extends Model
{
    use HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_EXPIRED = 'expired';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_SENT, self::STATUS_ACCEPTED, self::STATUS_DECLINED, self::STATUS_EXPIRED];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'job_applicant_id',
        'position_id',
        'salary',
        'notes',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'salary' => 'decimal:2',
        'offered_at' => 'datetime',
        'responded_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(JobApplicant::class, 'job_applicant_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
