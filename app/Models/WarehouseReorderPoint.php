<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\WarehouseReorderPointFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Titik pemesanan ulang per (gudang, produk) (T2B-PR5, #1000).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $product_id
 * @property string $min_qty
 * @property string|null $max_qty
 * @property string $reorder_qty
 * @property int|null $preferred_supplier_id
 * @property int $lead_time_days
 * @property bool $is_active
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 *
 * @method static Builder<static>|WarehouseReorderPoint active()
 * @method static Builder<static>|WarehouseReorderPoint newModelQuery()
 * @method static Builder<static>|WarehouseReorderPoint newQuery()
 * @method static Builder<static>|WarehouseReorderPoint query()
 *
 * @mixin \Eloquent
 */
class WarehouseReorderPoint extends Model
{
    /** @use HasFactory<WarehouseReorderPointFactory> */
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'warehouse_id',
        'product_id',
        'min_qty',
        'max_qty',
        'reorder_qty',
        'preferred_supplier_id',
        'lead_time_days',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'preferred_supplier_id' => 'integer',
        'min_qty' => 'decimal:4',
        'max_qty' => 'decimal:4',
        'reorder_qty' => 'decimal:4',
        'lead_time_days' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Pencarian bebas pada produk, gudang, dan pemasok preferensi (satu sumber untuk index & low-stock).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        $term = trim($search);

        if ($term === '') {
            return $query;
        }

        $like = '%' . addcslashes($term, '%_\\') . '%';

        return $query->where(function (Builder $inner) use ($like): void {
            $inner->whereHas('product', fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))
                ->orWhereHas('warehouse', fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like))
                ->orWhereHas('preferredSupplier', fn (Builder $q) => $q->where('name', 'like', $like));
        });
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
     * @return BelongsTo<Supplier, $this>
     */
    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'preferred_supplier_id');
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
}
