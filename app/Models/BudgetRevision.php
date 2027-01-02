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
 * Revisi anggaran beraudit (#2357). Menyimpan snapshot nominal sebelum/sesudah per baris
 * dan diterapkan secara atomik ke `budget_lines` saat disetujui. URL publik memakai `ulid`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $budget_id
 * @property int $revision_number
 * @property string $reason
 * @property string $status
 * @property int $requested_by
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_notes
 * @property string $previous_total_amount
 * @property string $new_total_amount
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Budget $budget
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read User|null $requester
 * @property-read User|null $reviewer
 * @property-read Collection<int, BudgetRevisionLine> $lines
 */
class BudgetRevision extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'budget_id',
        'revision_number',
        'reason',
        'status',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'previous_total_amount',
        'new_total_amount',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'revision_number' => 'integer',
        'reviewed_at' => 'datetime',
        'previous_total_amount' => 'decimal:2',
        'new_total_amount' => 'decimal:2',
    ];

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetRevisionLine::class);
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
