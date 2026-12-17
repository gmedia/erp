<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kebijakan toleransi 3-way match PO-GR-Bill per perusahaan (T8A-PR1, #1635).
 *
 * URL publik memakai `ulid` (Rule 10). Satu kebijakan aktif per perusahaan; evaluator
 * memakai nilai default yang sama bila kebijakan belum dibuat.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property numeric $qty_tolerance_percent
 * @property numeric $price_tolerance_percent
 * @property numeric $amount_tolerance_base
 * @property string $action_on_variance
 * @property bool $require_gr_for_stockable_items
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 *
 * @mixin \Eloquent
 */
class ThreeWayMatchPolicy extends Model
{
    use AssignsCompanyId, BuildsAttributeCasts, HasPublicUlid;

    public const ACTION_HOLD_FOR_APPROVAL = 'hold_for_approval';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'qty_tolerance_percent',
        'price_tolerance_percent',
        'amount_tolerance_base',
        'action_on_variance',
        'require_gr_for_stockable_items',
        'is_active',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->booleanCasts(['require_gr_for_stockable_items', 'is_active']),
            ...$this->decimalCasts([
                'qty_tolerance_percent',
                'price_tolerance_percent',
                'amount_tolerance_base',
            ], 4),
            'company_id' => 'integer',
        ];
    }
}
