<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ledger event tablet lantai pabrik yang idempoten per `(company_id, client_event_uuid)`
 * (T9B-PR7, #1684). `payload_hash` menyimpan SHA-256 payload kanonik agar replay identik
 * mengembalikan 200 tanpa menggandakan kuantitas, sedangkan payload berbeda ditolak 409.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $mes_work_session_id
 * @property int $production_order_id
 * @property int|null $bom_routing_operation_id
 * @property int $work_center_id
 * @property int|null $operator_employee_id
 * @property string $client_event_uuid
 * @property string $event_type
 * @property string $payload_hash
 * @property string $good_qty
 * @property string $scrap_qty
 * @property string|null $scrap_reason_code
 * @property string|null $scanned_gs1_raw
 * @property int|null $resolved_product_lot_id
 * @property Carbon $occurred_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read MesWorkSession|null $session
 * @property-read ProductionOrder $productionOrder
 * @property-read BomRoutingOperation|null $routingOperation
 * @property-read WorkCenter $workCenter
 * @property-read Employee|null $operator
 * @property-read ProductLot|null $resolvedLot
 * @property-read User|null $creator
 */
class MesOperationLog extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const EVENT_START = 'start';

    public const EVENT_PAUSE = 'pause';

    public const EVENT_RESUME = 'resume';

    public const EVENT_RECORD_OUTPUT = 'record_output';

    public const EVENT_RECORD_SCRAP = 'record_scrap';

    public const EVENT_SCAN_MATERIAL = 'scan_material';

    public const EVENT_COMPLETE_ORDER = 'complete_order';

    /**
     * @var list<string>
     */
    public const EVENT_TYPES = [
        self::EVENT_START,
        self::EVENT_PAUSE,
        self::EVENT_RESUME,
        self::EVENT_RECORD_OUTPUT,
        self::EVENT_RECORD_SCRAP,
        self::EVENT_SCAN_MATERIAL,
        self::EVENT_COMPLETE_ORDER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'mes_work_session_id',
        'production_order_id',
        'bom_routing_operation_id',
        'work_center_id',
        'operator_employee_id',
        'client_event_uuid',
        'event_type',
        'payload_hash',
        'good_qty',
        'scrap_qty',
        'scrap_reason_code',
        'scanned_gs1_raw',
        'resolved_product_lot_id',
        'occurred_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'mes_work_session_id' => 'integer',
        'production_order_id' => 'integer',
        'bom_routing_operation_id' => 'integer',
        'work_center_id' => 'integer',
        'operator_employee_id' => 'integer',
        'good_qty' => 'decimal:4',
        'scrap_qty' => 'decimal:4',
        'resolved_product_lot_id' => 'integer',
        'occurred_at' => 'datetime',
        'created_by' => 'integer',
    ];

    /**
     * @return BelongsTo<MesWorkSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(MesWorkSession::class, 'mes_work_session_id');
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
     * @return BelongsTo<ProductLot, $this>
     */
    public function resolvedLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'resolved_product_lot_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
