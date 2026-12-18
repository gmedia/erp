<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Output standar versi BOM (T9B-PR3, #1683): primary, co_product, atau by_product beserta
 * parameter alokasi biaya bersama (NRV, bobot fisik, atau persentase tetap).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $bom_version_id
 * @property int $product_id
 * @property string $output_role
 * @property numeric $yield_quantity
 * @property string $allocation_method
 * @property numeric|null $allocation_percent
 * @property numeric $estimated_selling_price
 * @property numeric $separable_further_cost
 * @property numeric $physical_weight_factor
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BomVersion $bomVersion
 * @property-read Product $product
 *
 * @mixin \Eloquent
 */
class BomVersionOutput extends Model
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
        'bom_version_id',
        'product_id',
        'output_role',
        'yield_quantity',
        'allocation_method',
        'allocation_percent',
        'estimated_selling_price',
        'separable_further_cost',
        'physical_weight_factor',
    ];

    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class);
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
            'bom_version_id' => 'integer',
            'product_id' => 'integer',
            'yield_quantity' => 'decimal:4',
            'allocation_percent' => 'decimal:4',
            'estimated_selling_price' => 'decimal:4',
            'separable_further_cost' => 'decimal:4',
            'physical_weight_factor' => 'decimal:4',
        ];
    }
}
