<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dampak Engineering Change Order pada perintah produksi yang sedang berjalan (T9B-PR5, #1677).
 *
 * Baris ini hanya mencatat kebijakan (`keep_snapshot` / `hold_for_review`) tanpa mengubah
 * status perintah produksi maupun snapshot item yang sudah dibuat.
 *
 * @property int $id
 * @property string $ulid
 * @property int $engineering_change_order_id
 * @property int $company_id
 * @property int $production_order_id
 * @property string $disposition
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EngineeringChangeOrder $eco
 * @property-read ProductionOrder $productionOrder
 * @property-read Company $company
 */
class EngineeringChangeOrderImpact extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const DISPOSITION_KEEP_SNAPSHOT = 'keep_snapshot';

    public const DISPOSITION_HOLD_FOR_REVIEW = 'hold_for_review';

    public const DISPOSITION_REVIEWED_CLEARED = 'reviewed_cleared';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'engineering_change_order_id',
        'company_id',
        'production_order_id',
        'disposition',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'engineering_change_order_id' => 'integer',
        'company_id' => 'integer',
        'production_order_id' => 'integer',
    ];

    /**
     * @return BelongsTo<EngineeringChangeOrder, $this>
     */
    public function eco(): BelongsTo
    {
        return $this->belongsTo(EngineeringChangeOrder::class, 'engineering_change_order_id');
    }

    /**
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }
}
