<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\StockReservationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Reservasi stok untuk baris SO stockable (blueprint §3.2 #4). Saldo fisik tetap di
 * `stock_movements`; tabel ini hanya menahan kuantitas agar tidak terjual dua kali.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $product_id
 * @property int $sales_order_id
 * @property int $sales_order_item_id
 * @property string $reserved_qty
 * @property string $fulfilled_qty
 * @property string $released_qty
 * @property string $status
 * @property Carbon|null $expires_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read Product $product
 * @property-read SalesOrder $salesOrder
 * @property-read SalesOrderItem $salesOrderItem
 * @property-read User|null $creator
 *
 * @method static Builder<static>|StockReservation newModelQuery()
 * @method static Builder<static>|StockReservation newQuery()
 * @method static Builder<static>|StockReservation query()
 *
 * @mixin \Eloquent
 */
class StockReservation extends Model
{
    /** @use HasFactory<StockReservationFactory> */
    use HasFactory, HasPublicUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PARTIALLY_FULFILLED = 'partially_fulfilled';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUS_RELEASED = 'released';

    public const STATUS_EXPIRED = 'expired';

    /**
     * Status yang masih menahan ATP.
     *
     * @var list<string>
     */
    public const HOLDING_STATUSES = [self::STATUS_ACTIVE, self::STATUS_PARTIALLY_FULFILLED];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'warehouse_id',
        'product_id',
        'sales_order_id',
        'sales_order_item_id',
        'reserved_qty',
        'fulfilled_qty',
        'released_qty',
        'status',
        'expires_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'sales_order_id' => 'integer',
        'sales_order_item_id' => 'integer',
        'reserved_qty' => 'decimal:2',
        'fulfilled_qty' => 'decimal:2',
        'released_qty' => 'decimal:2',
        'expires_at' => 'datetime',
        'created_by' => 'integer',
    ];

    /**
     * Sisa kuantitas yang masih ditahan: reserved - fulfilled - released (bcmath, skala 2).
     */
    public function remainingQty(): string
    {
        return bcsub(bcsub((string) $this->reserved_qty, (string) $this->fulfilled_qty, 2), (string) $this->released_qty, 2);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::HOLDING_STATUSES);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()));
    }

    /**
     * Reservasi yang sudah lewat batas waktunya, baik sudah ditandai `expired` maupun belum.
     */
    public function hasLapsed(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(Carbon::now()));
    }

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
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * @return BelongsTo<SalesOrderItem, $this>
     */
    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
