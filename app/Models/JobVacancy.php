<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Lowongan kerja recruitment (T6D-PR1, #1391).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int|null $department_id
 * @property int|null $position_id
 * @property string $code
 * @property string $title
 * @property string|null $description
 * @property string $employment_type
 * @property int $headcount
 * @property string $status
 * @property Carbon|null $opened_at
 * @property Carbon|null $closed_at
 */
class JobVacancy extends Model
{
    use HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED, self::STATUS_CANCELLED];

    /**
     * Transisi status lowongan yang diizinkan. Status hanya diubah lewat aksi, bukan CRUD biasa.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_OPEN, self::STATUS_CANCELLED],
        self::STATUS_OPEN => [self::STATUS_CLOSED, self::STATUS_CANCELLED],
        self::STATUS_CLOSED => [],
        self::STATUS_CANCELLED => [],
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'department_id',
        'position_id',
        'code',
        'title',
        'description',
        'employment_type',
        'headcount',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'headcount' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function applicants(): HasMany
    {
        return $this->hasMany(JobApplicant::class);
    }

    public function canTransitionTo(string $target): bool
    {
        return in_array($target, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
