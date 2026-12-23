<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Models\Concerns\DerivesCompanyFromRelation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Operasi routing BOM (Track 6B, T6B-PR1, #1332): satu langkah berurutan pada sebuah work center.
 *
 * @property int $id
 * @property int $bom_routing_id
 * @property int $sequence
 * @property int $work_center_id
 * @property string $operation_name
 * @property numeric $setup_minutes
 * @property numeric $run_minutes_per_unit
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BomRouting $routing
 * @property-read WorkCenter $workCenter
 *
 * @mixin \Eloquent
 */
class BomRoutingOperation extends Model implements HasOwningCompany
{
    use DerivesCompanyFromRelation;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bom_routing_id',
        'sequence',
        'work_center_id',
        'operation_name',
        'setup_minutes',
        'run_minutes_per_unit',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sequence' => 'integer',
        'setup_minutes' => 'decimal:2',
        'run_minutes_per_unit' => 'decimal:4',
    ];

    public function routing(): BelongsTo
    {
        return $this->belongsTo(BomRouting::class, 'bom_routing_id');
    }

    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class);
    }

    protected function companyOwnerRelation(): string
    {
        return 'routing';
    }
}
