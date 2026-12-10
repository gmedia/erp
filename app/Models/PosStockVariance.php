<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Varians stok (kekurangan) hasil penjualan POS yang menunggu rekonsiliasi (T6C-POS-PR2, #1246).
 * Nominal uang berupa string desimal (BCMath).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_order_id
 * @property int $pos_order_item_id
 * @property int $product_id
 * @property string $tracking_mode
 * @property string $shortage_quantity
 * @property string $provisional_unit_cost
 * @property string $provisional_cogs_amount
 * @property string $status
 * @property int|null $resolution_journal_entry_id
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosStockVariance extends Model
{
    use HasPublicUlid;

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_RESOLVED_VIA_RECEIPT = 'resolved_via_receipt';

    public const STATUS_RESOLVED_VIA_TRANSFER = 'resolved_via_transfer';

    public const STATUS_RESOLVED_VIA_INBOUND_ADJUSTMENT = 'resolved_via_inbound_adjustment';

    public const STATUS_RESOLVED_VIA_STOCKTAKE = 'resolved_via_stocktake';

    public const STATUS_VOIDED = 'voided';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'pos_order_id',
        'pos_order_item_id',
        'product_id',
        'tracking_mode',
        'shortage_quantity',
        'provisional_unit_cost',
        'provisional_cogs_amount',
        'status',
        'resolution_journal_entry_id',
        'resolved_by',
        'resolved_at',
        'notes',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    public function posOrderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function resolutionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'resolution_journal_entry_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shortage_quantity' => 'decimal:2',
            'provisional_unit_cost' => 'decimal:2',
            'provisional_cogs_amount' => 'decimal:2',
            'resolved_at' => 'datetime',
        ];
    }
}
