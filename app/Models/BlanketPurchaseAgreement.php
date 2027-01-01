<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Blanket Purchase Agreement / kontrak induk pembelian (#2304).
 *
 * Menyimpan plafon nilai kontrak, periode berlaku, item dengan harga kesepakatan,
 * dan status siklus (`draft`, `active`, `exhausted`, `expired`, `closed`).
 * URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $supplier_id
 * @property string $number
 * @property string $title
 * @property string $currency_code
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string|null $max_amount
 * @property string $committed_amount
 * @property string $status
 * @property string|null $terms
 * @property string|null $notes
 * @property Carbon|null $activated_at
 * @property Carbon|null $closed_at
 * @property string|null $close_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, BlanketPurchaseAgreementItem> $items
 * @property-read int|null $items_count
 * @property-read Collection<int, BlanketPurchaseAgreementRelease> $releases
 * @property-read int|null $releases_count
 * @property-read User|null $creator
 * @property-read User|null $updater
 */
class BlanketPurchaseAgreement extends Model
{
    use AssignsCompanyId, HasPublicUlid, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXHAUSTED = 'exhausted';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CLOSED = 'closed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_EXHAUSTED,
        self::STATUS_EXPIRED,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'supplier_id',
        'number',
        'title',
        'currency_code',
        'start_date',
        'end_date',
        'max_amount',
        'committed_amount',
        'status',
        'terms',
        'notes',
        'activated_at',
        'closed_at',
        'close_reason',
        'created_by',
        'updated_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency_code' => 'IDR',
        'committed_amount' => '0.0000',
        'status' => self::STATUS_DRAFT,
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'supplier_id' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'max_amount' => 'decimal:4',
        'committed_amount' => 'decimal:4',
        'activated_at' => 'datetime',
        'closed_at' => 'datetime',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<BlanketPurchaseAgreementItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BlanketPurchaseAgreementItem::class);
    }

    /**
     * @return HasMany<BlanketPurchaseAgreementRelease, $this>
     */
    public function releases(): HasMany
    {
        return $this->hasMany(BlanketPurchaseAgreementRelease::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Sisa plafon kontrak dalam skala 4 desimal; null bila kontrak tanpa plafon.
     */
    public function remainingMaxAmount(): ?string
    {
        if ($this->max_amount === null) {
            return null;
        }

        $remaining = bcsub((string) $this->max_amount, (string) $this->committed_amount, 4);

        return bccomp($remaining, '0', 4) < 0 ? '0.0000' : $remaining;
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
