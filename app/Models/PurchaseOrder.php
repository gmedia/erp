<?php

namespace App\Models;

use App\Actions\EntityStates\AssignPipelineAction;
use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\HasSupplierRelation;
use App\Traits\HasPipeline;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string|null $po_number
 * @property int $supplier_id
 * @property int $warehouse_id
 * @property Carbon $order_date
 * @property Carbon|null $expected_delivery_date
 * @property string|null $payment_terms
 * @property string $currency
 * @property numeric $subtotal
 * @property numeric $tax_amount
 * @property numeric $discount_amount
 * @property numeric $grand_total
 * @property numeric $exchange_rate
 * @property numeric|null $base_subtotal
 * @property numeric|null $base_tax_amount
 * @property numeric|null $base_grand_total
 * @property string $status
 * @property string|null $notes
 * @property string|null $shipping_address
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $supplier_acknowledged_at
 * @property int|null $supplier_acknowledged_by_portal_account_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $approver
 * @property-read User|null $creator
 * @property-read PortalAccount|null $supplierAcknowledgedByPortalAccount
 * @property-read Collection<int, PurchaseOrderItem> $items
 * @property-read int|null $items_count
 * @property-read Supplier $supplier
 * @property-read Warehouse $warehouse
 *
 * @method static \Database\Factories\PurchaseOrderFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereApprovedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereApprovedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereDiscountAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereExpectedDeliveryDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereGrandTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereOrderDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder wherePaymentTerms($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder wherePoNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereShippingAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereSubtotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereSupplierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereTaxAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseOrder whereWarehouseId($value)
 *
 * @mixin \Eloquent
 */
class PurchaseOrder extends Model
{
    /** @use HasFactory<PurchaseOrderFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPipeline, HasPublicUlid, HasSupplierRelation;

    /**
     * Statuses that are only produced by the approval flow, the pipeline submit, or
     * goods receipt (PurchaseOrderReceiptService). Never reached by a manual transition.
     *
     * @var list<string>
     */
    public const APPROVAL_OUTCOME_STATUSES = [
        'confirmed',
        'rejected',
        'partially_received',
        'fully_received',
    ];

    public const STATUS_DRAFT = 'draft';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'po_number',
        'supplier_id',
        'warehouse_id',
        'order_date',
        'expected_delivery_date',
        'payment_terms',
        'currency',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'grand_total',
        'exchange_rate',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'status',
        'notes',
        'shipping_address',
        'approved_by',
        'approved_at',
        'supplier_acknowledged_at',
        'supplier_acknowledged_by_portal_account_id',
        'created_by',
    ];

    /**
     * Auto-assign the po_lifecycle pipeline (initial state: draft) on creation,
     * so every creation path (API, import, seeder) gets a pipeline state.
     */
    protected static function booted(): void
    {
        static::created(function (PurchaseOrder $purchaseOrder): void {
            app(AssignPipelineAction::class)->execute($purchaseOrder);
        });
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Akun portal vendor yang mengonfirmasi PO (T5B-PR4, #1295).
     */
    public function supplierAcknowledgedByPortalAccount(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class, 'supplier_acknowledged_by_portal_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function taxDocumentLines(): MorphMany
    {
        return $this->morphMany(TaxDocumentLine::class, 'taxable');
    }

    protected function casts(): array
    {
        return [
            ...$this->dateCasts([
                'order_date',
                'expected_delivery_date',
            ]),
            ...$this->decimalCasts([
                'subtotal',
                'tax_amount',
                'discount_amount',
                'grand_total',
            ]),
            'exchange_rate' => 'decimal:6',
            'base_subtotal' => 'decimal:2',
            'base_tax_amount' => 'decimal:2',
            'base_grand_total' => 'decimal:2',
            ...$this->datetimeCasts([
                'approved_at',
                'supplier_acknowledged_at',
            ]),
        ];
    }
}
