<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Pesanan subkontrak (T6B-PR5, #1343).
 *
 * Siklus status: draft -> issued | cancelled, issued -> in_progress | cancelled,
 * in_progress -> completed. `completed` dan `cancelled` bersifat terminal (tidak dapat diubah).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $supplier_id
 * @property int|null $bill_of_material_id
 * @property int|null $production_order_id
 * @property string $order_number
 * @property string $status
 * @property Carbon|null $issued_at
 * @property Carbon|null $due_date
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Supplier $supplier
 * @property-read BillOfMaterial|null $billOfMaterial
 * @property-read ProductionOrder|null $productionOrder
 * @property-read Collection<int, SubcontractOrderItem> $items
 * @property-read Collection<int, SubcontractComponentIssue> $componentIssues
 * @property-read Collection<int, GoodsReceipt> $goodsReceipts
 */
class SubcontractOrder extends Model
{
    use HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const DOCUMENT_TYPE = 'subcontract_order';

    public const DOCUMENT_PREFIX = 'SCO';

    /**
     * Peta transisi status yang sah. Status terminal memetakan ke daftar kosong.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_ISSUED, self::STATUS_CANCELLED],
        self::STATUS_ISSUED => [self::STATUS_IN_PROGRESS, self::STATUS_CANCELLED],
        self::STATUS_IN_PROGRESS => [self::STATUS_COMPLETED],
        self::STATUS_COMPLETED => [],
        self::STATUS_CANCELLED => [],
    ];

    /**
     * Relasi yang selalu dimuat untuk respons API.
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'company:id,name',
        'branch:id,name,company_id',
        'supplier:id,name,email,branch_id',
        'billOfMaterial:id,finished_product_id,raw_material_id,quantity,unit_id',
        'billOfMaterial.finishedProduct:id,code,name',
        'billOfMaterial.rawMaterial:id,code,name',
        'productionOrder:id,ulid,order_number,status,product_id,branch_id,company_id',
        'items.product:id,code,name,unit_id,tracking_mode',
        'items.product.unit:id,name,symbol',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'supplier_id',
        'bill_of_material_id',
        'production_order_id',
        'order_number',
        'status',
        'issued_at',
        'due_date',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'supplier_id' => 'integer',
        'bill_of_material_id' => 'integer',
        'production_order_id' => 'integer',
        'issued_at' => 'datetime',
        'due_date' => 'date',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function billOfMaterial(): BelongsTo
    {
        return $this->belongsTo(BillOfMaterial::class);
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubcontractOrderItem::class);
    }

    public function componentIssues(): HasMany
    {
        return $this->hasMany(SubcontractComponentIssue::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isTerminal(): bool
    {
        return (self::TRANSITIONS[$this->status] ?? []) === [];
    }

    public function scopeDraft($query)
    {
        return $query->where('status', self::STATUS_DRAFT);
    }
}
