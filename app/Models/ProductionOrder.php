<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\ProductionOrderFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Perintah produksi (T4B-PR3a, #1084). Memakai ApprovalFlow (approvable: production_order) dengan SoD:
 * pengaju dan pembuat dokumen tidak boleh menyetujui/merilisnya. Konsumsi stok, output, dan jurnal WIP
 * ada di T4B-PR3b.
 *
 * @property int $id
 * @property string $ulid
 * @property string $order_number
 * @property int $product_id
 * @property int|null $branch_id
 * @property int|null $company_id
 * @property int|null $bom_version_id
 * @property int|null $source_warehouse_id
 * @property int|null $target_warehouse_id
 * @property int|null $department_id
 * @property int|null $sales_order_id
 * @property numeric $quantity_completed
 * @property numeric $quantity_scrapped
 * @property numeric $material_cost
 * @property numeric $overhead_cost
 * @property numeric $variance_cost
 * @property int|null $wip_journal_entry_id
 * @property int|null $completion_journal_entry_id
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $released_by
 * @property Carbon|null $released_at
 * @property numeric $quantity
 * @property int $unit_id
 * @property Carbon|null $planned_start_date
 * @property Carbon|null $planned_end_date
 * @property Carbon|null $actual_start_date
 * @property Carbon|null $actual_end_date
 * @property string $status
 * @property numeric $total_cost
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read User|null $creator
 * @property-read Collection<int, ProductionOrderItem> $items
 * @property-read int|null $items_count
 * @property-read Product $product
 * @property-read Unit|null $unit
 * @property-read BomVersion|null $bomVersion
 * @property-read Warehouse|null $sourceWarehouse
 * @property-read Warehouse|null $targetWarehouse
 * @property-read JournalEntry|null $wipJournalEntry
 * @property-read JournalEntry|null $completionJournalEntry
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder completed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder draft()
 * @method static \Database\Factories\ProductionOrderFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder inProgress()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereActualEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereActualStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereOrderNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder wherePlannedEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder wherePlannedStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereTotalCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereUnitId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrder whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class ProductionOrder extends Model implements EnforcesApprovalSoD
{
    /** @use HasFactory<ProductionOrderFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_RELEASED = 'released';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const DOCUMENT_TYPE = 'production_order';

    public const DOCUMENT_PREFIX = 'PRD';

    /** Relasi yang selalu dimuat untuk respons API. */
    public const RESOURCE_RELATIONS = [
        'product:id,code,name,tracking_mode',
        'unit:id,name,symbol',
        'branch:id,name',
        'sourceWarehouse:id,code,name,branch_id',
        'targetWarehouse:id,code,name,branch_id',
        'bomVersion:id,ulid,bom_header_id,version_number,status,standard_batch_size,standard_overhead_cost',
        'bomVersion.header:id,ulid,code,name',
        'creator:id,name',
        'salesOrder:id,order_number',
        'wipJournalEntry:id,entry_number',
        'completionJournalEntry:id,entry_number',
        'items.product:id,code,name,tracking_mode',
        'items.unit:id,name,symbol',
        'items.warehouse:id,code,name',
        'items.productLot:id,ulid,lot_number,product_id',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_number',
        'product_id',
        'branch_id',
        'company_id',
        'bom_version_id',
        'source_warehouse_id',
        'target_warehouse_id',
        'department_id',
        'sales_order_id',
        'quantity_completed',
        'quantity_scrapped',
        'material_cost',
        'overhead_cost',
        'variance_cost',
        'wip_journal_entry_id',
        'completion_journal_entry_id',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'released_by',
        'released_at',
        'quantity',
        'unit_id',
        'planned_start_date',
        'planned_end_date',
        'actual_start_date',
        'actual_end_date',
        'status',
        'total_cost',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'planned_start_date' => 'date',
        'planned_end_date' => 'date',
        'actual_start_date' => 'date',
        'actual_end_date' => 'date',
        'quantity_completed' => 'decimal:4',
        'quantity_scrapped' => 'decimal:4',
        'material_cost' => 'decimal:2',
        'overhead_cost' => 'decimal:2',
        'variance_cost' => 'decimal:2',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class);
    }

    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function targetWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'target_warehouse_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionOrderItem::class);
    }

    public function wipJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'wip_journal_entry_id');
    }

    public function completionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'completion_journal_entry_id');
    }

    /**
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    /**
     * SoD: pengaju dan pembuat perintah produksi tidak boleh menyetujui/merilisnya.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $ids = array_filter([$this->submitted_by, $this->created_by], fn ($id): bool => $id !== null);

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', 'in_progress');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }
}
