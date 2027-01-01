<?php

namespace App\Models;

use Database\Factories\PurchaseRfqSupplierFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $purchase_rfq_id
 * @property int $supplier_id
 * @property Carbon|null $invited_at
 * @property Carbon|null $responded_at
 * @property string $status
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PurchaseRfq $purchaseRfq
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, PurchaseRfqQuote> $quotes
 *
 * @method static \Database\Factories\PurchaseRfqSupplierFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqSupplier newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqSupplier newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqSupplier query()
 *
 * @mixin \Eloquent
 */
class PurchaseRfqSupplier extends Model
{
    /** @use HasFactory<PurchaseRfqSupplierFactory> */
    use HasFactory;

    public const STATUS_INVITED = 'invited';

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_DECLINED = 'declined';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_INVITED,
        self::STATUS_QUOTED,
        self::STATUS_DECLINED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purchase_rfq_id',
        'supplier_id',
        'invited_at',
        'responded_at',
        'status',
        'notes',
    ];

    public function purchaseRfq(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfq::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseRfqQuote::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invited_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }
}
