<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Rencana inspeksi mutu (T6B-PR3, #1334).
 *
 * `stage` menentukan titik pemeriksaan di rantai pasok: `incoming` (penerimaan),
 * `in_process` (selama produksi), `final` (sebelum barang jadi dilepas).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $code
 * @property string $name
 * @property string $stage
 * @property int|null $product_id
 * @property int|null $product_category_id
 * @property array<string, mixed> $criteria
 * @property bool $is_active
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read Product|null $product
 * @property-read ProductCategory|null $productCategory
 * @property-read Collection<int, QcInspection> $inspections
 */
class QcInspectionPlan extends Model
{
    use HasPublicUlid;

    public const STAGE_INCOMING = 'incoming';

    public const STAGE_IN_PROCESS = 'in_process';

    public const STAGE_FINAL = 'final';

    /**
     * @var list<string>
     */
    public const STAGES = [
        self::STAGE_INCOMING,
        self::STAGE_IN_PROCESS,
        self::STAGE_FINAL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'stage',
        'product_id',
        'product_category_id',
        'criteria',
        'is_active',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'product_id' => 'integer',
        'product_category_id' => 'integer',
        'criteria' => 'array',
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productCategory(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(QcInspection::class, 'qc_inspection_plan_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
