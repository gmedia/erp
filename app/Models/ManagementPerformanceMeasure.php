<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ManagementPerformanceMeasureFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Definisi Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) per perusahaan untuk rekonsiliasi PSAK 118 (#2287).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $base_subtotal
 * @property list<array{label: string, sign: 'add'|'subtract', account_codes: list<string>}> $adjustments
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 *
 * @method static Builder<static>|ManagementPerformanceMeasure active()
 * @method static Builder<static>|ManagementPerformanceMeasure ordered()
 * @method static \Database\Factories\ManagementPerformanceMeasureFactory factory($count = null, $state = [])
 */
class ManagementPerformanceMeasure extends Model
{
    use AssignsCompanyId;

    /** @use HasFactory<ManagementPerformanceMeasureFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const BASE_OPERATING_PROFIT = 'operating_profit';

    public const BASE_PROFIT_BEFORE_FINANCING_AND_INCOME_TAX = 'profit_before_financing_and_income_tax';

    public const BASE_NET_PROFIT = 'net_profit';

    /** @var list<string> Exact subtotal keys emitted by Psak118IncomeStatementBuilder. */
    public const BASE_SUBTOTALS = [
        self::BASE_OPERATING_PROFIT,
        self::BASE_PROFIT_BEFORE_FINANCING_AND_INCOME_TAX,
        self::BASE_NET_PROFIT,
    ];

    public const SIGN_ADD = 'add';

    public const SIGN_SUBTRACT = 'subtract';

    /** @var list<string> */
    public const SIGNS = [
        self::SIGN_ADD,
        self::SIGN_SUBTRACT,
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'description',
        'base_subtotal',
        'adjustments',
        'is_active',
        'sort_order',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'adjustments' => 'array',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('code')->orderBy('id');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
