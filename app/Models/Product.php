<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\ScopesByCompanyOrGlobalBranch;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $company_id
 * @property string $ulid
 * @property string $code Product/Service code (SKU)
 * @property string $name
 * @property string|null $description
 * @property string $type
 * @property int $product_category_id
 * @property int $unit_id
 * @property int|null $branch_id
 * @property numeric $cost Production/purchase cost per unit
 * @property numeric $selling_price Default selling price
 * @property string $billing_model How this product is billed
 * @property string $tracking_mode none|lot|serial
 * @property string $picking_strategy fifo|fefo
 * @property int|null $shelf_life_days
 * @property string $status
 * @property string|null $notes
 * @property int|null $variant_group_id
 * @property list<string>|null $variant_values Nilai varian, satu per opsi grup dengan urutan yang sama
 * @property string|null $variant_key Sidik `variant_values`, unik di dalam grup
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, BillOfMaterial> $billOfMaterials
 * @property-read int|null $bill_of_materials_count
 * @property-read Branch|null $branch
 * @property-read ProductCategory $category
 * @property-read Collection<int, ProductDependency> $dependencies
 * @property-read int|null $dependencies_count
 * @property-read Collection<int, ProductPrice> $prices
 * @property-read int|null $prices_count
 * @property-read Collection<int, ProductionOrder> $productionOrders
 * @property-read int|null $production_orders_count
 * @property-read Collection<int, ProductDependency> $relatedTo
 * @property-read int|null $related_to_count
 * @property-read Collection<int, SubscriptionPlan> $subscriptionPlans
 * @property-read int|null $subscription_plans_count
 * @property-read Unit $unit
 * @property-read Collection<int, ProductUnitConversion> $unitConversions
 * @property-read ProductVariantGroup|null $variantGroup
 * @property-read Collection<int, BillOfMaterial> $usedInBillOfMaterials
 * @property-read int|null $used_in_bill_of_materials_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product active()
 * @method static \Database\Factories\ProductFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product ofType(string $type)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereBillingModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereProductCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSellingPrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereUnitId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid, ScopesByCompanyOrGlobalBranch;

    public const TRACKING_NONE = 'none';

    public const TRACKING_LOT = 'lot';

    public const TRACKING_SERIAL = 'serial';

    public const PICKING_FIFO = 'fifo';

    public const PICKING_FEFO = 'fefo';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        'type',
        'product_category_id',
        'unit_id',
        'branch_id',
        'cost',
        'selling_price',
        'weight_kg',
        'volume_m3',
        'billing_model',
        'tracking_mode',
        'picking_strategy',
        'shelf_life_days',
        'status',
        'notes',
    ];

    /**
     * Baris yang kodenya tidak boleh sama dengan produk perusahaan ini: produk perusahaan itu sendiri dan produk bersama
     * (tanpa `company_id`). Kode produk bersama dibandingkan dengan semua produk, jadi `$companyId` diisi null.
     */
    public static function limitToCodeScope(EloquentBuilder|QueryBuilder $query, ?int $companyId): void
    {
        if ($companyId !== null) {
            $query->where(fn (EloquentBuilder|QueryBuilder $scope) => $scope->where('company_id', $companyId)->orWhereNull('company_id'));
        }
    }

    protected static function booted(): void
    {
        // Grup varian tanpa anggota tidak berguna, jadi ikut dihapus bersama produk terakhirnya.
        static::deleted(function (self $product): void {
            if ($product->variant_group_id === null) {
                return;
            }

            // Kunci grup dulu: varian yang sedang dibuat bersamaan harus sudah terlihat saat anggota dihitung.
            $group = ProductVariantGroup::query()->lockForUpdate()->find($product->variant_group_id);

            if ($group !== null && ! $group->products()->exists()) {
                $group->delete();
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** Satuan selain satuan stok, beserta isinya. */
    public function unitConversions(): HasMany
    {
        return $this->hasMany(ProductUnitConversion::class)->orderBy('id');
    }

    public function variantGroup(): BelongsTo
    {
        return $this->belongsTo(ProductVariantGroup::class, 'variant_group_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function billOfMaterials(): HasMany
    {
        return $this->hasMany(BillOfMaterial::class, 'finished_product_id');
    }

    public function usedInBillOfMaterials(): HasMany
    {
        return $this->hasMany(BillOfMaterial::class, 'raw_material_id');
    }

    public function productionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class);
    }

    public function dependencies(): HasMany
    {
        return $this->hasMany(ProductDependency::class, 'product_id');
    }

    public function relatedTo(): HasMany
    {
        return $this->hasMany(ProductDependency::class, 'related_product_id');
    }

    public function subscriptionPlans(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(ProductLot::class);
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }

    public function usesLotTracking(): bool
    {
        return $this->tracking_mode === self::TRACKING_LOT;
    }

    public function usesSerialTracking(): bool
    {
        return $this->tracking_mode === self::TRACKING_SERIAL;
    }

    public function requiresTracking(): bool
    {
        return $this->usesLotTracking() || $this->usesSerialTracking();
    }

    /**
     * Produk jasa tidak dikelola stoknya sehingga tidak wajib memiliki penerimaan barang (GR)
     * pada 3-way match.
     */
    public function isStockable(): bool
    {
        return $this->type !== 'service';
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    protected function casts(): array
    {
        return [
            ...$this->decimalCasts([
                'cost',
                'selling_price',
            ]),
            ...$this->decimalCasts(['weight_kg'], 4),
            ...$this->decimalCasts(['volume_m3'], 6),
            ...$this->integerCasts([
                'shelf_life_days',
                'variant_group_id',
            ]),
            'variant_values' => 'array',
        ];
    }
}
