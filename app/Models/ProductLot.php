<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Lot batch stok per gudang (T2B-PR1, #991).
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property string $lot_number
 * @property Carbon|null $manufacture_date
 * @property Carbon|null $expiry_date
 * @property numeric $qty_on_hand
 * @property numeric $qty_reserved
 * @property numeric $unit_cost
 * @property string $status
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read Collection<int, ProductSerial> $serials
 * @property-read Collection<int, StockMovementLot> $movementLots
 *
 * @mixin \Eloquent
 */
class ProductLot extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_QUARANTINE = 'quarantine';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_DEPLETED = 'depleted';

    /**
     * Status lot yang dapat dipilih saat pembuatan lot lewat API (rejected hanya lewat disposisi QC).
     *
     * @var list<string>
     */
    public const SELECTABLE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_QUARANTINE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'product_id',
        'warehouse_id',
        'lot_number',
        'manufacture_date',
        'expiry_date',
        'qty_on_hand',
        'qty_reserved',
        'unit_cost',
        'status',
        'notes',
    ];

    /**
     * Nilai mentah kuantitas sebagai string numerik; null/kosong/non-numerik menjadi '0.00'.
     */
    private static function decimalOrZero(mixed $raw): string
    {
        return is_numeric($raw) ? (string) $raw : '0.00';
    }

    /**
     * Kuantitas yang bisa dialokasikan = on hand - reserved (bcmath, presisi 2 desimal).
     */
    public function availableQuantity(): string
    {
        return bcsub(
            self::decimalOrZero($this->attributes['qty_on_hand'] ?? null),
            self::decimalOrZero($this->attributes['qty_reserved'] ?? null),
            2,
        );
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class, 'product_lot_id');
    }

    public function movementLots(): HasMany
    {
        return $this->hasMany(StockMovementLot::class, 'product_lot_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'branch_id',
                'company_id',
                'product_id',
                'warehouse_id',
            ]),
            ...$this->dateCasts([
                'manufacture_date',
                'expiry_date',
            ]),
            ...$this->decimalCasts([
                'qty_on_hand',
                'qty_reserved',
                'unit_cost',
            ]),
        ];
    }
}
