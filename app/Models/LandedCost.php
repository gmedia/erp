<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\LandedCostFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Biaya tambahan pembelian yang dialokasikan ke baris penerimaan barang (T2B-PR7, #1015).
 *
 * @property int $id
 * @property string $ulid
 * @property string $landed_cost_number
 * @property int|null $company_id
 * @property int $branch_id
 * @property int $goods_receipt_id
 * @property Carbon $cost_date
 * @property string $allocation_method
 * @property string $currency
 * @property string $exchange_rate
 * @property string $total_cost
 * @property string $base_total_cost
 * @property string $status
 * @property string|null $notes
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property int|null $created_by
 *
 * @method static Builder<static>|LandedCost newModelQuery()
 * @method static Builder<static>|LandedCost newQuery()
 * @method static Builder<static>|LandedCost query()
 *
 * @mixin \Eloquent
 */
class LandedCost extends Model
{
    /** @use HasFactory<LandedCostFactory> */
    use HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    public const METHOD_VALUE = 'value';

    public const METHOD_QUANTITY = 'quantity';

    public const METHOD_EQUAL = 'equal';

    public const ALLOCATION_METHODS = [
        self::METHOD_VALUE,
        self::METHOD_QUANTITY,
        self::METHOD_EQUAL,
    ];

    /**
     * Relasi yang dimuat pada respons detail/ubah (satu sumber untuk controller & resource).
     */
    public const RESOURCE_RELATIONS = [
        'company',
        'branch',
        'goodsReceipt',
        'lines.supplier',
        'lines.supplierBill',
        'lines.creditAccount',
        'allocations.goodsReceiptItem',
        'allocations.product',
        'allocations.warehouse',
        'poster',
        'canceller',
        'creator',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'landed_cost_number',
        'company_id',
        'branch_id',
        'goods_receipt_id',
        'cost_date',
        'allocation_method',
        'currency',
        'exchange_rate',
        'total_cost',
        'base_total_cost',
        'status',
        'notes',
        'posted_by',
        'posted_at',
        'cancelled_by',
        'cancelled_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'goods_receipt_id' => 'integer',
        'cost_date' => 'date',
        'exchange_rate' => 'decimal:6',
        'total_cost' => 'decimal:2',
        'base_total_cost' => 'decimal:2',
        'posted_by' => 'integer',
        'posted_at' => 'datetime',
        'cancelled_by' => 'integer',
        'cancelled_at' => 'datetime',
        'created_by' => 'integer',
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
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * @return HasMany<LandedCostLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(LandedCostLine::class);
    }

    /**
     * @return HasMany<LandedCostAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(LandedCostAllocation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
