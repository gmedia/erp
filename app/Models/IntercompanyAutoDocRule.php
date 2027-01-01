<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Aturan pairing dokumen antar perusahaan opt-in (#2310): perusahaan pembeli (buyer) dengan
 * pemasoknya dipasangkan ke perusahaan penjual (seller) dengan pelanggannya. Semua flag
 * generasi otomatis default false; pembuatan dokumen target hanya lewat endpoint mirror eksplisit.
 *
 * @property int $id
 * @property string $ulid
 * @property int $buyer_company_id
 * @property int $seller_company_id
 * @property int|null $buyer_branch_id
 * @property int|null $seller_branch_id
 * @property int $buyer_supplier_id
 * @property int $seller_customer_id
 * @property int|null $buyer_warehouse_id
 * @property int|null $seller_warehouse_id
 * @property bool $is_enabled
 * @property bool $auto_generate_so_from_po
 * @property bool $auto_generate_bill_from_invoice
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class IntercompanyAutoDocRule extends Model
{
    use BuildsAttributeCasts, HasPublicUlid;

    /** @var list<string> */
    public const RESOURCE_RELATIONS = [
        'buyerCompany:id,ulid,code,name',
        'sellerCompany:id,ulid,code,name',
        'buyerBranch:id,name,company_id',
        'sellerBranch:id,name,company_id',
        'buyerSupplier:id,ulid,name,company_id',
        'sellerCustomer:id,ulid,name,company_id',
        'buyerWarehouse:id,ulid,name,company_id',
        'sellerWarehouse:id,ulid,name,company_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_enabled' => false,
        'auto_generate_so_from_po' => false,
        'auto_generate_bill_from_invoice' => false,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'buyer_company_id',
        'seller_company_id',
        'buyer_branch_id',
        'seller_branch_id',
        'buyer_supplier_id',
        'seller_customer_id',
        'buyer_warehouse_id',
        'seller_warehouse_id',
        'is_enabled',
        'auto_generate_so_from_po',
        'auto_generate_bill_from_invoice',
        'notes',
        'created_by',
        'updated_by',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function buyerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'buyer_company_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function sellerCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'seller_company_id');
    }

    public function buyerBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'buyer_branch_id');
    }

    public function sellerBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'seller_branch_id');
    }

    public function buyerSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'buyer_supplier_id');
    }

    public function sellerCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'seller_customer_id');
    }

    public function buyerWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'buyer_warehouse_id');
    }

    public function sellerWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'seller_warehouse_id');
    }

    /**
     * @return HasMany<IntercompanyAutoDocLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(IntercompanyAutoDocLink::class, 'rule_id');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            ...$this->booleanCasts([
                'is_enabled',
                'auto_generate_so_from_po',
                'auto_generate_bill_from_invoice',
            ]),
            ...$this->integerCasts([
                'buyer_company_id',
                'seller_company_id',
                'buyer_branch_id',
                'seller_branch_id',
                'buyer_supplier_id',
                'seller_customer_id',
                'buyer_warehouse_id',
                'seller_warehouse_id',
                'created_by',
                'updated_by',
            ]),
        ];
    }
}
