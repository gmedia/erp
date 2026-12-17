<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasProductRelation;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $company_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property int|null $warehouse_bin_id
 * @property string $movement_type
 * @property numeric $quantity_in
 * @property numeric $quantity_out
 * @property numeric $balance_after
 * @property numeric|null $unit_cost
 * @property numeric|null $average_cost_after
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property string|null $reference_number
 * @property string|null $notes
 * @property Carbon $moved_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read WarehouseBin|null $warehouseBin
 *
 * @method static \Database\Factories\StockMovementFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereAverageCostAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereBalanceAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereMovedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereMovementType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereQuantityIn($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereQuantityOut($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereReferenceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereReferenceNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereReferenceType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereUnitCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|StockMovement whereWarehouseId($value)
 *
 * @mixin \Eloquent
 */
class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasProductRelation;

    /**
     * Nilai movement_type legacy yang dikenal (23 nilai). Sejak Track 7C PR1 (#1578) kolom
     * `stock_movements.movement_type` bertipe VARCHAR(40) sehingga tipe baru tidak perlu
     * migrasi ENUM; daftar ini dipertahankan untuk validasi filter listing.
     *
     * @var list<string>
     */
    public const MOVEMENT_TYPES = [
        'goods_receipt',
        'supplier_return',
        'transfer_out',
        'transfer_in',
        'adjustment_in',
        'adjustment_out',
        'production_consume',
        'production_output',
        'sales',
        'sales_return',
        'goods_receipt_reversal',
        'supplier_return_reversal',
        'adjustment_reversal',
        'transfer_out_reversal',
        'transfer_in_reversal',
        'sales_reversal',
        'sales_return_reversal',
        'landed_cost_adjustment',
        'landed_cost_reversal',
        'production_consume_reversal',
        'production_output_reversal',
        'pos_return',
        'subcontract_issue',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'warehouse_id',
        'warehouse_bin_id',
        'movement_type',
        'quantity_in',
        'quantity_out',
        'balance_after',
        'unit_cost',
        'average_cost_after',
        'reference_type',
        'reference_id',
        'source_line_id',
        'reference_number',
        'notes',
        'moved_at',
        'created_by',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Lokasi bin opsional (T5C1-PR1): null = pergerakan level gudang (perilaku lama).
     *
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function warehouseBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<StockMovementLot, $this>
     */
    public function lotAllocations(): HasMany
    {
        return $this->hasMany(StockMovementLot::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'product_id',
                'warehouse_id',
                'warehouse_bin_id',
                'reference_id',
                'created_by',
            ]),
            ...$this->decimalCasts([
                'quantity_in',
                'quantity_out',
                'balance_after',
                'unit_cost',
                'average_cost_after',
            ]),
            ...$this->datetimeCasts([
                'moved_at',
                'created_at',
                'updated_at',
            ]),
        ];
    }
}
