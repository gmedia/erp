<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Output aktual perintah produksi (T9B-PR3, #1683): kuantitas baik/scrap, parameter alokasi,
 * serta hasil alokasi biaya bersama (`allocated_total_cost`, `allocated_unit_cost`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $production_order_id
 * @property int $product_id
 * @property string $output_role
 * @property string $allocation_method
 * @property numeric|null $allocation_percent
 * @property numeric $planned_qty
 * @property numeric $actual_good_qty
 * @property numeric $scrap_qty
 * @property numeric $estimated_selling_price
 * @property numeric $separable_further_cost
 * @property numeric $physical_weight_factor
 * @property numeric $allocated_total_cost
 * @property numeric $allocated_unit_cost
 * @property string|null $lot_code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ProductionOrder $productionOrder
 * @property-read Product $product
 *
 * @mixin \Eloquent
 */
class ProductionOrderOutput extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const ROLE_PRIMARY = 'primary';

    public const ROLE_CO_PRODUCT = 'co_product';

    public const ROLE_BY_PRODUCT = 'by_product';

    public const METHOD_NRV = 'nrv';

    public const METHOD_WEIGHT = 'weight';

    public const METHOD_FIXED_PERCENT = 'fixed_percent';

    public const METHOD_BY_PRODUCT_CREDIT = 'by_product_credit';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'production_order_id',
        'product_id',
        'output_role',
        'allocation_method',
        'allocation_percent',
        'planned_qty',
        'actual_good_qty',
        'scrap_qty',
        'estimated_selling_price',
        'separable_further_cost',
        'physical_weight_factor',
        'allocated_total_cost',
        'allocated_unit_cost',
        'lot_code',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'production_order_id' => 'integer',
            'product_id' => 'integer',
            'allocation_percent' => 'decimal:4',
            'planned_qty' => 'decimal:4',
            'actual_good_qty' => 'decimal:4',
            'scrap_qty' => 'decimal:4',
            'estimated_selling_price' => 'decimal:4',
            'separable_further_cost' => 'decimal:4',
            'physical_weight_factor' => 'decimal:4',
            'allocated_total_cost' => 'decimal:2',
            'allocated_unit_cost' => 'decimal:6',
        ];
    }
}
