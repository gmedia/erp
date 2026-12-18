<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Segmen operasi terjadwal pada work center untuk satu tanggal kerja (T9B-PR1, #1676).
 *
 * Satu operasi routing dapat memiliki beberapa segmen (`segment_index` 1..K) bila durasinya
 * melebihi kapasitas harian work center atau tersisa kapasitas pada hari berikutnya.
 *
 * @property int $id
 * @property string $ulid
 * @property int $schedule_run_id
 * @property int $company_id
 * @property int $work_center_id
 * @property int $production_order_id
 * @property int $bom_routing_operation_id
 * @property int $operation_sequence
 * @property int $segment_index
 * @property Carbon|null $scheduled_date
 * @property numeric $allocated_minutes
 * @property numeric $work_center_daily_capacity_minutes
 * @property numeric $daily_utilization_pct
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read WorkCenterScheduleRun $run
 * @property-read WorkCenter $workCenter
 * @property-read ProductionOrder $productionOrder
 * @property-read BomRoutingOperation $routingOperation
 *
 * @mixin \Eloquent
 */
class WorkCenterScheduledOperation extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'schedule_run_id',
        'company_id',
        'work_center_id',
        'production_order_id',
        'bom_routing_operation_id',
        'operation_sequence',
        'segment_index',
        'scheduled_date',
        'allocated_minutes',
        'work_center_daily_capacity_minutes',
        'daily_utilization_pct',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'schedule_run_id' => 'integer',
        'company_id' => 'integer',
        'work_center_id' => 'integer',
        'production_order_id' => 'integer',
        'bom_routing_operation_id' => 'integer',
        'operation_sequence' => 'integer',
        'segment_index' => 'integer',
        'scheduled_date' => 'date',
        'allocated_minutes' => 'decimal:2',
        'work_center_daily_capacity_minutes' => 'decimal:2',
        'daily_utilization_pct' => 'decimal:2',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkCenterScheduleRun::class, 'schedule_run_id');
    }

    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class);
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function routingOperation(): BelongsTo
    {
        return $this->belongsTo(BomRoutingOperation::class, 'bom_routing_operation_id');
    }
}
