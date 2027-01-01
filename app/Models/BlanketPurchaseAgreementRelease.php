<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat release call-off Blanket Purchase Agreement ke Purchase Order (#2304).
 *
 * @property int $id
 * @property int $company_id
 * @property int $blanket_purchase_agreement_id
 * @property int $purchase_order_id
 * @property string $released_amount
 * @property Carbon $released_at
 * @property int|null $released_by
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BlanketPurchaseAgreement $agreement
 * @property-read PurchaseOrder $purchaseOrder
 * @property-read User|null $releaser
 */
class BlanketPurchaseAgreementRelease extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'blanket_purchase_agreement_id',
        'purchase_order_id',
        'released_amount',
        'released_at',
        'released_by',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'blanket_purchase_agreement_id' => 'integer',
        'purchase_order_id' => 'integer',
        'released_amount' => 'decimal:4',
        'released_at' => 'datetime',
        'released_by' => 'integer',
    ];

    /**
     * @return BelongsTo<BlanketPurchaseAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(BlanketPurchaseAgreement::class, 'blanket_purchase_agreement_id');
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
