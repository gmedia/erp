<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ledger operasi RF WMS offline (Track 7C PR2, #1587).
 *
 * `client_operation_id` unik per perusahaan dan menjadi kunci replay idempoten. Snapshot
 * `response_payload` disimpan agar pengiriman ulang tidak menggandakan movement stok atau
 * mengonsumsi reservasi dua kali.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property string $client_operation_id
 * @property string $operation_type
 * @property string|null $target_ulid
 * @property int|null $pick_task_id
 * @property int|null $reservation_id
 * @property int $warehouse_bin_id
 * @property int $product_id
 * @property int|null $product_lot_id
 * @property string $quantity
 * @property string $applied_quantity
 * @property string|null $scanned_barcode
 * @property Carbon|null $scanned_at
 * @property string $status
 * @property string|null $resolution_strategy
 * @property string|null $supersedes_operation_id
 * @property array<string, mixed>|null $response_payload
 * @property int $performed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read WarehouseBin $warehouseBin
 * @property-read Product $product
 * @property-read ProductLot|null $productLot
 * @property-read WarehousePickTask|null $pickTask
 * @property-read WmsPickReservation|null $reservation
 * @property-read User $performedByUser
 */
class WmsOfflineScanOperation extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const OPERATION_PICK = 'pick';

    public const OPERATION_PUTAWAY = 'putaway';

    public const OPERATION_BIN_TRANSFER = 'bin_transfer';

    public const OPERATION_CYCLE_COUNT = 'cycle_count';

    /**
     * @var list<string>
     */
    public const OPERATION_TYPES = [
        self::OPERATION_PICK,
        self::OPERATION_PUTAWAY,
        self::OPERATION_BIN_TRANSFER,
        self::OPERATION_CYCLE_COUNT,
    ];

    public const STATUS_APPLIED = 'applied';

    public const STATUS_CONFLICT = 'conflict';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_APPLIED,
        self::STATUS_CONFLICT,
    ];

    public const RESOLUTION_USE_ALTERNATE = 'use_alternate';

    public const RESOLUTION_PARTIAL_PICK = 'partial_pick';

    /**
     * @var list<string>
     */
    public const RESOLUTION_STRATEGIES = [
        self::RESOLUTION_USE_ALTERNATE,
        self::RESOLUTION_PARTIAL_PICK,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'warehouse_id',
        'client_operation_id',
        'operation_type',
        'target_ulid',
        'pick_task_id',
        'reservation_id',
        'warehouse_bin_id',
        'product_id',
        'product_lot_id',
        'quantity',
        'applied_quantity',
        'scanned_barcode',
        'scanned_at',
        'status',
        'resolution_strategy',
        'supersedes_operation_id',
        'response_payload',
        'performed_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'warehouse_id' => 'integer',
        'pick_task_id' => 'integer',
        'reservation_id' => 'integer',
        'warehouse_bin_id' => 'integer',
        'product_id' => 'integer',
        'product_lot_id' => 'integer',
        'quantity' => 'decimal:4',
        'applied_quantity' => 'decimal:4',
        'scanned_at' => 'datetime',
        'response_payload' => 'array',
        'performed_by' => 'integer',
    ];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeApplied(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPLIED);
    }

    public function isApplied(): bool
    {
        return $this->status === self::STATUS_APPLIED;
    }

    public function isConflict(): bool
    {
        return $this->status === self::STATUS_CONFLICT;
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
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function warehouseBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductLot, $this>
     */
    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    /**
     * @return BelongsTo<WarehousePickTask, $this>
     */
    public function pickTask(): BelongsTo
    {
        return $this->belongsTo(WarehousePickTask::class);
    }

    /**
     * @return BelongsTo<WmsPickReservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(WmsPickReservation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function performedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
