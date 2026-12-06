<?php

namespace App\Models;

use Database\Factories\LandedCostLineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu komponen biaya landed cost (freight, bea, asuransi, dst.) beserta akun kredit (utang/beban).
 *
 * @property int $id
 * @property int $landed_cost_id
 * @property string $cost_type
 * @property string $description
 * @property int|null $supplier_id
 * @property int|null $supplier_bill_id
 * @property int $credit_account_id
 * @property string $amount
 * @property string $base_amount
 *
 * @method static Builder<static>|LandedCostLine newModelQuery()
 * @method static Builder<static>|LandedCostLine newQuery()
 * @method static Builder<static>|LandedCostLine query()
 *
 * @mixin \Eloquent
 */
class LandedCostLine extends Model
{
    /** @use HasFactory<LandedCostLineFactory> */
    use HasFactory;

    public const COST_TYPE_FREIGHT = 'freight';

    public const COST_TYPE_CUSTOMS = 'customs';

    public const COST_TYPE_INSURANCE = 'insurance';

    public const COST_TYPE_HANDLING = 'handling';

    public const COST_TYPE_OTHER = 'other';

    public const COST_TYPES = [
        self::COST_TYPE_FREIGHT,
        self::COST_TYPE_CUSTOMS,
        self::COST_TYPE_INSURANCE,
        self::COST_TYPE_HANDLING,
        self::COST_TYPE_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'landed_cost_id',
        'cost_type',
        'description',
        'supplier_id',
        'supplier_bill_id',
        'credit_account_id',
        'amount',
        'base_amount',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'landed_cost_id' => 'integer',
        'supplier_id' => 'integer',
        'supplier_bill_id' => 'integer',
        'credit_account_id' => 'integer',
        'amount' => 'decimal:2',
        'base_amount' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<LandedCost, $this>
     */
    public function landedCost(): BelongsTo
    {
        return $this->belongsTo(LandedCost::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<SupplierBill, $this>
     */
    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'credit_account_id');
    }
}
