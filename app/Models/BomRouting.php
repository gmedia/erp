<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Routing BOM (Track 6B, T6B-PR1, #1332): urutan operasi per baris BOM dengan work center dan waktu
 * setup/run. Biaya standar routing dihitung murni dengan BCMath (tanpa float).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $bill_of_material_id
 * @property string $code
 * @property string $name
 * @property bool $is_default
 * @property bool $is_active
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read BillOfMaterial $billOfMaterial
 * @property-read Collection<int, BomRoutingOperation> $operations
 *
 * @mixin \Eloquent
 */
class BomRouting extends Model
{
    use HasPublicUlid;

    /** Relasi yang selalu dimuat untuk respons API. */
    public const RESOURCE_RELATIONS = [
        'company:id,name',
        'billOfMaterial:id,bom_version_id,finished_product_id,raw_material_id',
        'billOfMaterial.version:id,ulid,bom_header_id,standard_batch_size',
        'operations.workCenter:id,ulid,code,name,branch_id,is_active,run_rate_per_hour,overhead_rate_per_hour,setup_rate_per_hour',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bill_of_material_id',
        'code',
        'name',
        'is_default',
        'is_active',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function billOfMaterial(): BelongsTo
    {
        return $this->belongsTo(BillOfMaterial::class, 'bill_of_material_id');
    }

    public function operations(): HasMany
    {
        return $this->hasMany(BomRoutingOperation::class)->orderBy('sequence');
    }

    /**
     * Biaya run + overhead standar per unit (setup tidak termasuk karena berlaku per batch/order).
     */
    public function standardCostPerUnit(): string
    {
        $total = '0';

        foreach ($this->operations as $operation) {
            $workCenter = $operation->workCenter;
            $ratePerMinute = bcdiv(
                bcadd($this->amount($workCenter->run_rate_per_hour), $this->amount($workCenter->overhead_rate_per_hour), 8),
                '60',
                8,
            );

            $total = bcadd($total, bcmul($this->amount($operation->run_minutes_per_unit), $ratePerMinute, 8), 8);
        }

        return BcMath::round($total, 2);
    }

    /**
     * Total biaya setup seluruh operasi (sekali per batch/order), murni BCMath.
     */
    public function standardSetupCost(): string
    {
        $total = '0';

        foreach ($this->operations as $operation) {
            $workCenter = $operation->workCenter;
            $ratePerMinute = bcdiv($this->amount($workCenter->setup_rate_per_hour), '60', 8);
            $total = bcadd($total, bcmul($this->amount($operation->setup_minutes), $ratePerMinute, 8), 8);
        }

        return BcMath::round($total, 2);
    }

    /**
     * Biaya standar untuk satu batch: setup + biaya per unit * ukuran batch.
     */
    public function standardCostForBatch(string $batchSize): string
    {
        $batchSize = trim($batchSize);
        $batch = $batchSize === '' ? '0' : $batchSize;

        return BcMath::round(
            bcadd($this->standardSetupCost(), bcmul($this->standardCostPerUnit(), $batch, 8), 8),
            2,
        );
    }

    /**
     * Normalisasi nilai desimal nullable/kosong menjadi string numerik aman untuk BCMath.
     */
    private function amount(mixed $value): string
    {
        if ($value === null) {
            return '0';
        }

        $value = trim((string) $value);

        return $value === '' ? '0' : $value;
    }
}
