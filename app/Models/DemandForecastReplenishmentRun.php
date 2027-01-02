<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $target_type
 * @property int|null $purchase_request_id
 * @property int|null $purchase_rfq_id
 * @property string $idempotency_key
 * @property int $item_count
 * @property string $total_requested_qty
 * @property array<string, mixed>|null $forecast_params_json
 * @property int|null $created_by
 * @property Carbon $executed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read PurchaseRequest|null $purchaseRequest
 * @property-read PurchaseRfq|null $purchaseRfq
 * @property-read User|null $creator
 */
class DemandForecastReplenishmentRun extends Model
{
    use HasPublicUlid;

    public const TARGET_PURCHASE_REQUEST = 'purchase_request';

    public const TARGET_PURCHASE_RFQ = 'purchase_rfq';

    /**
     * @var list<string>
     */
    public const TARGETS = [
        self::TARGET_PURCHASE_REQUEST,
        self::TARGET_PURCHASE_RFQ,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'target_type',
        'purchase_request_id',
        'purchase_rfq_id',
        'idempotency_key',
        'item_count',
        'total_requested_qty',
        'forecast_params_json',
        'created_by',
        'executed_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function purchaseRfq(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfq::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'purchase_request_id' => 'integer',
            'purchase_rfq_id' => 'integer',
            'item_count' => 'integer',
            'total_requested_qty' => 'decimal:4',
            'forecast_params_json' => 'array',
            'created_by' => 'integer',
            'executed_at' => 'datetime',
        ];
    }

    /**
     * Entitas baru hanya dilayani lewat ULID (tanpa fallback id numerik).
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
