<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris eliminasi konsolidasi: otomatis (antar perusahaan) atau manual (T4D-PR5, #1098).
 *
 * @property int $id
 * @property string $ulid
 * @property int $consolidation_run_id
 * @property string $elimination_type
 * @property int|null $source_company_id
 * @property int|null $target_company_id
 * @property string $debit_account_code
 * @property string $credit_account_code
 * @property string $amount
 * @property string|null $description
 * @property bool $is_automatic
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ConsolidationRun $consolidationRun
 *
 * @mixin \Eloquent
 */
class ConsolidationElimination extends Model
{
    use BuildsAttributeCasts, HasPublicUlid, LogsFinancialActivity;

    public const TYPE_AUTO_IC_BALANCE = 'auto_ic_balance';

    public const TYPE_AUTO_IC_PNL = 'auto_ic_pnl';

    public const TYPE_AUTO_IC_UNREALIZED_INVENTORY = 'auto_ic_unrealized_inventory';

    public const TYPE_MANUAL_UNREALIZED_PROFIT = 'manual_unrealized_profit';

    public const TYPE_MANUAL_INVESTMENT_EQUITY = 'manual_investment_equity';

    public const TYPE_MANUAL_OTHER = 'manual_other';

    /**
     * @var list<string>
     */
    public const AUTOMATIC_TYPES = [
        self::TYPE_AUTO_IC_BALANCE,
        self::TYPE_AUTO_IC_PNL,
        self::TYPE_AUTO_IC_UNREALIZED_INVENTORY,
    ];

    /**
     * @var list<string>
     */
    public const MANUAL_TYPES = [
        self::TYPE_MANUAL_UNREALIZED_PROFIT,
        self::TYPE_MANUAL_INVESTMENT_EQUITY,
        self::TYPE_MANUAL_OTHER,
    ];

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_AUTO_IC_BALANCE,
        self::TYPE_AUTO_IC_PNL,
        self::TYPE_AUTO_IC_UNREALIZED_INVENTORY,
        self::TYPE_MANUAL_UNREALIZED_PROFIT,
        self::TYPE_MANUAL_INVESTMENT_EQUITY,
        self::TYPE_MANUAL_OTHER,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_automatic' => false,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'consolidation_run_id',
        'elimination_type',
        'source_company_id',
        'target_company_id',
        'debit_account_code',
        'credit_account_code',
        'amount',
        'description',
        'is_automatic',
        'created_by',
    ];

    /**
     * @return BelongsTo<ConsolidationRun, $this>
     */
    public function consolidationRun(): BelongsTo
    {
        return $this->belongsTo(ConsolidationRun::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['consolidation_run_id', 'source_company_id', 'target_company_id', 'created_by']),
            ...$this->decimalCasts(['amount']),
            ...$this->booleanCasts(['is_automatic']),
        ];
    }
}
