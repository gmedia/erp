<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jejak audit tautan dokumen hasil mirror antar perusahaan (#2310). Unik per
 * (source_type, source_id, target_type) sehingga pemanggilan ulang mirror tidak pernah
 * membuat dokumen target ganda.
 *
 * @property int $id
 * @property string $ulid
 * @property int $rule_id
 * @property string $source_type
 * @property int $source_id
 * @property int $source_company_id
 * @property string $target_type
 * @property int $target_id
 * @property int $target_company_id
 * @property int|null $generated_by
 * @property Carbon $generated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class IntercompanyAutoDocLink extends Model
{
    use BuildsAttributeCasts, HasPublicUlid;

    public const SOURCE_PURCHASE_ORDER = 'purchase_order';

    public const SOURCE_CUSTOMER_INVOICE = 'customer_invoice';

    public const TARGET_SALES_ORDER = 'sales_order';

    public const TARGET_SUPPLIER_BILL = 'supplier_bill';

    /** @var list<string> */
    public const SOURCE_TYPES = [self::SOURCE_PURCHASE_ORDER, self::SOURCE_CUSTOMER_INVOICE];

    /** @var list<string> */
    public const TARGET_TYPES = [self::TARGET_SALES_ORDER, self::TARGET_SUPPLIER_BILL];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rule_id',
        'source_type',
        'source_id',
        'source_company_id',
        'target_type',
        'target_id',
        'target_company_id',
        'generated_by',
        'generated_at',
    ];

    /**
     * @return BelongsTo<IntercompanyAutoDocRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(IntercompanyAutoDocRule::class, 'rule_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function sourceCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'source_company_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function targetCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'target_company_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            ...$this->datetimeCasts(['generated_at']),
            ...$this->integerCasts([
                'rule_id',
                'source_id',
                'source_company_id',
                'target_id',
                'target_company_id',
                'generated_by',
            ]),
        ];
    }
}
