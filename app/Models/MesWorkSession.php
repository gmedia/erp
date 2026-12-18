<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Sesi kerja operator Shop-Floor Tablet MES per work center (T9B-PR7, #1684).
 * Satu sesi aktif/paused per order + work center; akumulasi waktu aktif dipakai untuk
 * menghitung biaya tenaga kerja/overhead aktual saat order diselesaikan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $production_order_id
 * @property int|null $bom_routing_operation_id
 * @property int $work_center_id
 * @property int|null $operator_employee_id
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $ended_at
 * @property int $accumulated_active_seconds
 * @property string $reported_good_qty
 * @property string $reported_scrap_qty
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read ProductionOrder $productionOrder
 * @property-read BomRoutingOperation|null $routingOperation
 * @property-read WorkCenter $workCenter
 * @property-read Employee|null $operator
 * @property-read User|null $creator
 * @property-read Collection<int, MesOperationLog> $logs
 */
class MesWorkSession extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_COMPLETED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'production_order_id',
        'bom_routing_operation_id',
        'work_center_id',
        'operator_employee_id',
        'status',
        'started_at',
        'paused_at',
        'ended_at',
        'accumulated_active_seconds',
        'reported_good_qty',
        'reported_scrap_qty',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'production_order_id' => 'integer',
        'bom_routing_operation_id' => 'integer',
        'work_center_id' => 'integer',
        'operator_employee_id' => 'integer',
        'started_at' => 'datetime',
        'paused_at' => 'datetime',
        'ended_at' => 'datetime',
        'accumulated_active_seconds' => 'integer',
        'reported_good_qty' => 'decimal:4',
        'reported_scrap_qty' => 'decimal:4',
        'created_by' => 'integer',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    /**
     * @return BelongsTo<BomRoutingOperation, $this>
     */
    public function routingOperation(): BelongsTo
    {
        return $this->belongsTo(BomRoutingOperation::class, 'bom_routing_operation_id');
    }

    /**
     * @return BelongsTo<WorkCenter, $this>
     */
    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'operator_employee_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<MesOperationLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(MesOperationLog::class, 'mes_work_session_id');
    }
}
