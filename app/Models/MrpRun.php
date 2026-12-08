<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Hasil perhitungan MRP yang tidak berubah (T4B-PR4, #1096). Baris hasil ada di {@see MrpRunLine}.
 * Rekomendasi (draf PR / Perintah Produksi) dibuat terpisah oleh GenerateMrpRecommendationsAction.
 *
 * @property int $id
 * @property string $ulid
 * @property string $run_number
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int|null $warehouse_id
 * @property Carbon $horizon_date
 * @property string $status
 * @property int $total_items_analyzed
 * @property int $shortage_items_count
 * @property int $generated_pr_count
 * @property int $generated_mo_count
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read Warehouse|null $warehouse
 * @property-read User|null $creator
 * @property-read Collection<int, MrpRunLine> $lines
 *
 * @mixin \Eloquent
 */
class MrpRun extends Model
{
    use HasPublicUlid;

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_RECOMMENDATIONS_GENERATED = 'recommendations_generated';

    public const DOCUMENT_TYPE = 'mrp_run';

    public const DOCUMENT_PREFIX = 'MRP';

    /** Relasi yang dimuat untuk respons detail. */
    public const DETAIL_RELATIONS = [
        'branch:id,name',
        'warehouse:id,code,name',
        'creator:id,name',
        'lines.product:id,code,name',
        'lines.warehouse:id,code,name',
        'lines.bomVersion:id,ulid,bom_header_id,version_number',
        'lines.generatedPurchaseRequest:id,pr_number,status',
        'lines.generatedProductionOrder:id,ulid,order_number,status',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'run_number',
        'company_id',
        'branch_id',
        'warehouse_id',
        'horizon_date',
        'status',
        'total_items_analyzed',
        'shortage_items_count',
        'generated_pr_count',
        'generated_mo_count',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'horizon_date' => 'date',
        'total_items_analyzed' => 'integer',
        'shortage_items_count' => 'integer',
        'generated_pr_count' => 'integer',
        'generated_mo_count' => 'integer',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<MrpRunLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(MrpRunLine::class)->orderBy('id');
    }
}
