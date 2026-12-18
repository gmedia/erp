<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Buku lot persediaan antar perusahaan untuk eliminasi laba belum terealisasi (T9A-PR4, #1681).
 *
 * URL publik memakai ULID (`ulid`); PK bigint tetap untuk FK dan relasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $parent_company_id
 * @property int $seller_company_id
 * @property int $buyer_company_id
 * @property int $product_id
 * @property string $lot_code
 * @property string $transfer_reference
 * @property Carbon $transfer_date
 * @property string $quantity_transferred
 * @property string $quantity_on_hand
 * @property string $seller_unit_cost_functional
 * @property string $buyer_unit_cost_functional
 * @property string|null $notes
 * @property int|null $locked_consolidation_run_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $parentCompany
 * @property-read Company|null $sellerCompany
 * @property-read Company|null $buyerCompany
 * @property-read Product|null $product
 * @property-read ConsolidationRun|null $lockedConsolidationRun
 * @property-read User|null $creator
 *
 * @mixin \Eloquent
 */
class IntercompanyInventoryLotLedger extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'parent_company_id',
        'seller_company_id',
        'buyer_company_id',
        'product_id',
        'lot_code',
        'transfer_reference',
        'transfer_date',
        'quantity_transferred',
        'quantity_on_hand',
        'seller_unit_cost_functional',
        'buyer_unit_cost_functional',
        'notes',
        'locked_consolidation_run_id',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'parent_company_id' => 'integer',
        'seller_company_id' => 'integer',
        'buyer_company_id' => 'integer',
        'product_id' => 'integer',
        'transfer_date' => 'date',
        'quantity_transferred' => 'decimal:4',
        'quantity_on_hand' => 'decimal:4',
        'seller_unit_cost_functional' => 'decimal:4',
        'buyer_unit_cost_functional' => 'decimal:4',
        'locked_consolidation_run_id' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function parentCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'parent_company_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function sellerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'seller_company_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function buyerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'buyer_company_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ConsolidationRun, $this>
     */
    public function lockedConsolidationRun(): BelongsTo
    {
        return $this->belongsTo(ConsolidationRun::class, 'locked_consolidation_run_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
