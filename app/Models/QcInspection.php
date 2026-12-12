<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Catatan inspeksi mutu (T6B-PR3, #1334).
 *
 * Invariant kuantitas: `passed_qty + failed_qty <= inspected_qty`. Rasio kepatuhan
 * (`compliance_pct`) dihitung murni dengan BCMath, bebas pembagian nol.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int|null $qc_inspection_plan_id
 * @property string $inspection_number
 * @property string $source_type
 * @property int $source_id
 * @property int $product_id
 * @property int|null $product_lot_id
 * @property string $inspected_qty
 * @property string $passed_qty
 * @property string $failed_qty
 * @property string $status
 * @property int|null $inspector_user_id
 * @property Carbon|null $inspected_at
 * @property array<string, mixed>|null $results
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read QcInspectionPlan|null $plan
 * @property-read Product|null $product
 * @property-read ProductLot|null $productLot
 * @property-read User|null $inspector
 */
class QcInspection extends Model
{
    use HasPublicUlid;

    public const SOURCE_GOODS_RECEIPT = 'goods_receipt';

    public const SOURCE_PRODUCTION_ORDER = 'production_order';

    /**
     * @var list<string>
     */
    public const SOURCE_TYPES = [
        self::SOURCE_GOODS_RECEIPT,
        self::SOURCE_PRODUCTION_ORDER,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CONDITIONAL = 'conditional';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PASSED,
        self::STATUS_FAILED,
        self::STATUS_CONDITIONAL,
    ];

    /**
     * Status terminal tidak dapat diubah lagi.
     *
     * @var list<string>
     */
    public const TERMINAL_STATUSES = [
        self::STATUS_PASSED,
        self::STATUS_FAILED,
        self::STATUS_CONDITIONAL,
    ];

    /**
     * Transisi status yang diizinkan pada endpoint rekam hasil.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::STATUS_DRAFT => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_PASSED,
            self::STATUS_FAILED,
            self::STATUS_CONDITIONAL,
        ],
        self::STATUS_IN_PROGRESS => [
            self::STATUS_PASSED,
            self::STATUS_FAILED,
            self::STATUS_CONDITIONAL,
        ],
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'qc_inspection_plan_id',
        'inspection_number',
        'source_type',
        'source_id',
        'product_id',
        'product_lot_id',
        'inspected_qty',
        'passed_qty',
        'failed_qty',
        'status',
        'inspector_user_id',
        'inspected_at',
        'results',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'qc_inspection_plan_id' => 'integer',
        'source_id' => 'integer',
        'product_id' => 'integer',
        'product_lot_id' => 'integer',
        'inspected_qty' => 'decimal:4',
        'passed_qty' => 'decimal:4',
        'failed_qty' => 'decimal:4',
        'inspector_user_id' => 'integer',
        'inspected_at' => 'datetime',
        'results' => 'array',
    ];

    /**
     * Normalisasi nilai decimal dari database/string tanpa konversi float.
     */
    private static function normalizeDecimal(mixed $raw): string
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }

        if (! is_string($raw)) {
            return '0.0000';
        }

        $text = trim($raw);

        if (preg_match('/^-?\d{1,14}(\.\d{1,4})?$/', $text) !== 1) {
            return '0.0000';
        }

        return bcadd($text, '0', 4);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(QcInspectionPlan::class, 'qc_inspection_plan_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_user_id');
    }

    /**
     * Persentase lolos terhadap kuantitas yang diinspeksi (skala 2, half-up).
     * Kuantitas inspeksi nol menghasilkan `0.00` (bebas pembagian nol).
     */
    public function compliancePct(): string
    {
        $inspected = self::normalizeDecimal($this->getAttribute('inspected_qty'));

        if (bccomp($inspected, '0.0000', 4) === 0) {
            return '0.00';
        }

        $passed = self::normalizeDecimal($this->getAttribute('passed_qty'));
        $percentage = bcdiv(bcmul($passed, '100', 8), $inspected, 8);

        return bcadd(BcMath::round($percentage, 2), '0', 2);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeTerminal(Builder $query): Builder
    {
        return $query->whereIn('status', self::TERMINAL_STATUSES);
    }
}
