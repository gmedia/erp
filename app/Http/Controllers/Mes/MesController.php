<?php

namespace App\Http\Controllers\Mes;

use App\Actions\Mes\RecordMesOperationEventAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\BomRoutingOperation;
use App\Models\Employee;
use App\Models\MesOperationLog;
use App\Models\MesWorkSession;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkCenter;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * REST API Shop-Floor Tablet MES (T9B-PR7, #1684). Parameter rute sesi memakai ULID (Rule 10).
 *
 * - `GET /api/mes`: antrean order `released`/`in_progress` + sesi aktif + work center.
 * - `GET /api/mes/sessions/{mesWorkSession}`: detail sesi beserta log event.
 * - `POST /api/mes/events`: event tablet idempoten (201 baru, 200 replay, 409 payload konflik).
 * - `POST /api/mes/orders/{productionOrder}/complete`: penyelesaian 1-tap lewat action MES.
 *
 * Terlingkup perusahaan aktif + cabang operator; record perusahaan/cabang lain ditolak 404.
 */
class MesController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $user = Auth::user() instanceof User ? Auth::user() : null;
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId);

        $orderQuery = ProductionOrder::query()
            ->with(['product:id,code,name,tracking_mode', 'unit:id,name,symbol', 'branch:id,name'])
            ->whereIn('status', [ProductionOrder::STATUS_RELEASED, ProductionOrder::STATUS_IN_PROGRESS])
            ->orderByRaw(
                'CASE WHEN status = ? THEN 0 ELSE 1 END',
                [ProductionOrder::STATUS_IN_PROGRESS],
            )
            ->orderBy('planned_start_date')
            ->orderBy('id');
        CompanyQueryScope::apply($orderQuery, $companyId);
        $this->applyBranchFilter($orderQuery, $allowedBranchIds, $scopedBranchId);

        $sessionQuery = MesWorkSession::query()
            ->with([
                'productionOrder:id,ulid,order_number,status,product_id,quantity,unit_id,branch_id,company_id',
                'workCenter:id,ulid,code,name,branch_id,company_id,run_rate_per_hour,overhead_rate_per_hour,setup_rate_per_hour,is_active',
                'operator:id,employee_id,name',
            ])
            ->whereIn('status', [MesWorkSession::STATUS_ACTIVE, MesWorkSession::STATUS_PAUSED])
            ->orderByRaw(
                'CASE WHEN status = ? THEN 0 ELSE 1 END',
                [MesWorkSession::STATUS_ACTIVE],
            )
            ->orderByDesc('id');
        CompanyQueryScope::apply($sessionQuery, $companyId);
        $this->applyBranchFilter($sessionQuery, $allowedBranchIds, $scopedBranchId);

        $workCenterQuery = WorkCenter::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('code');

        if ($allowedBranchIds === []) {
            $workCenterQuery->whereRaw('1 = 0');
        } elseif ($scopedBranchId !== null) {
            $workCenterQuery->where(fn (Builder $query) => $query->where('branch_id', $scopedBranchId)->orWhereNull('branch_id'));
        } else {
            $workCenterQuery->where(fn (Builder $query) => $query->whereIn('branch_id', $allowedBranchIds)->orWhereNull('branch_id'));
        }

        return response()->json([
            'data' => [
                'orders' => $orderQuery->get()->map(fn (ProductionOrder $order): array => $this->serializeOrder($order))->values()->all(),
                'sessions' => $sessionQuery->get()->map(fn (MesWorkSession $session): array => $this->serializeSession($session))->values()->all(),
                'work_centers' => $workCenterQuery->get()->map(fn (WorkCenter $center): array => $this->serializeWorkCenter($center))->values()->all(),
            ],
        ]);
    }

    public function sessions(Request $request, MesWorkSession $mesWorkSession): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $mesWorkSession->company_id);
        $this->abortUnlessBranchInScope($mesWorkSession->branch_id !== null ? (int) $mesWorkSession->branch_id : null);

        $mesWorkSession->load([
            'productionOrder:id,ulid,order_number,status,product_id,quantity,unit_id,branch_id,company_id',
            'routingOperation:id,bom_routing_id,sequence,work_center_id,operation_name',
            'workCenter:id,ulid,code,name,branch_id,company_id,run_rate_per_hour,overhead_rate_per_hour,setup_rate_per_hour,is_active',
            'operator:id,employee_id,name',
            'logs' => fn ($query) => $query->orderBy('id'),
        ]);

        return response()->json([
            'data' => $this->serializeSession($mesWorkSession, includeLogs: true),
        ]);
    }

    public function recordEvent(Request $request, RecordMesOperationEventAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $user = Auth::user() instanceof User ? Auth::user() : null;

        $validated = $request->validate([
            'client_event_uuid' => ['required', 'string', 'max:64'],
            'production_order_id' => ['required', 'integer', 'min:1'],
            'work_center_id' => ['required', 'integer', 'min:1'],
            'event_type' => ['required', 'string', Rule::in(MesOperationLog::EVENT_TYPES)],
            'good_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_reason_code' => ['nullable', 'string', 'max:48'],
            'scanned_gs1_raw' => ['nullable', 'string', 'max:255'],
            'operator_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'bom_routing_operation_id' => ['nullable', 'integer', 'exists:bom_routing_operations,id'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $result = $action->execute($validated, $companyId, $this->resolveBranchScope(null), $user);

        return $this->eventResponse($result);
    }

    public function completeOrder(Request $request, ProductionOrder $productionOrder, RecordMesOperationEventAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $user = Auth::user() instanceof User ? Auth::user() : null;
        $allowedBranchId = $this->resolveBranchScope(null);

        $orderCompanyId = $productionOrder->company_id !== null
            ? (int) $productionOrder->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($orderCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }

        $this->abortUnlessBranchInScope($productionOrder->branch_id !== null ? (int) $productionOrder->branch_id : null);

        $validated = $request->validate([
            'client_event_uuid' => ['required', 'string', 'max:64'],
            'work_center_id' => ['nullable', 'integer', 'min:1'],
            'good_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_reason_code' => ['nullable', 'string', 'max:48'],
            'operator_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'bom_routing_operation_id' => ['nullable', 'integer', 'exists:bom_routing_operations,id'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $workCenterId = isset($validated['work_center_id']) ? (int) $validated['work_center_id'] : null;

        if ($workCenterId === null) {
            $workCenterId = MesWorkSession::query()
                ->where('company_id', $companyId)
                ->where('production_order_id', $productionOrder->id)
                ->whereIn('status', [MesWorkSession::STATUS_ACTIVE, MesWorkSession::STATUS_PAUSED])
                ->orderByDesc('id')
                ->value('work_center_id');
        }

        if ($workCenterId === null) {
            $workCenterId = WorkCenter::query()
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->when(
                    $allowedBranchId !== null,
                    fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->where('branch_id', $allowedBranchId)->orWhereNull('branch_id')),
                )
                ->orderBy('id')
                ->value('id');
        }

        if ($workCenterId === null) {
            throw ApiErrorException::translated(422, 'mes.invalid_operation_state', 'mes.invalid_operation_state');
        }

        $result = $action->execute([
            'client_event_uuid' => $validated['client_event_uuid'],
            'production_order_id' => $productionOrder->id,
            'work_center_id' => $workCenterId,
            'event_type' => MesOperationLog::EVENT_COMPLETE_ORDER,
            'good_qty' => $validated['good_qty'] ?? null,
            'scrap_qty' => $validated['scrap_qty'] ?? null,
            'scrap_reason_code' => $validated['scrap_reason_code'] ?? null,
            'scanned_gs1_raw' => null,
            'operator_employee_id' => $validated['operator_employee_id'] ?? null,
            'bom_routing_operation_id' => $validated['bom_routing_operation_id'] ?? null,
            'occurred_at' => $validated['occurred_at'] ?? null,
        ], $companyId, $allowedBranchId, $user);

        return $this->eventResponse($result);
    }

    /**
     * Controller menyembunyikan keberadaan record perusahaan lain sebagai 404.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'operator_employee_id' => Employee::class,
            'bom_routing_operation_id' => BomRoutingOperation::class,
        ];
    }

    /**
     * @param  list<int>  $allowedBranchIds
     */
    private function applyBranchFilter(Builder $query, array $allowedBranchIds, ?int $scopedBranchId): void
    {
        if ($allowedBranchIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('branch_id', $allowedBranchIds);

        if ($scopedBranchId !== null) {
            $query->where('branch_id', $scopedBranchId);
        }
    }

    /**
     * @param  array{replayed: bool, log: MesOperationLog, session: MesWorkSession|null, production_order: ProductionOrder|null}  $result
     */
    private function eventResponse(array $result): JsonResponse
    {
        $log = $result['log'];
        $session = $result['session'];
        $order = $result['production_order'];

        return response()->json([
            'data' => [
                'replayed' => $result['replayed'],
                'log' => $this->serializeLog($log),
                'session' => $session !== null ? $this->serializeSession($session) : null,
                'production_order' => $order !== null ? $this->serializeOrder($order) : null,
            ],
            'replayed' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeOrder(ProductionOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'product_id' => (int) $order->product_id,
            'quantity' => (string) $order->quantity,
            'quantity_completed' => (string) $order->quantity_completed,
            'quantity_scrapped' => (string) $order->quantity_scrapped,
            'unit_id' => (int) $order->unit_id,
            'branch_id' => $order->branch_id !== null ? (int) $order->branch_id : null,
            'company_id' => $order->company_id !== null ? (int) $order->company_id : null,
            'actual_start_date' => $order->actual_start_date?->toDateString(),
            'actual_end_date' => $order->actual_end_date?->toDateString(),
            'overhead_cost' => (string) $order->overhead_cost,
            'total_cost' => (string) $order->total_cost,
            'product' => $order->relationLoaded('product')
                ? [
                    'id' => (int) $order->product->id,
                    'code' => $order->product->code,
                    'name' => $order->product->name,
                ]
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSession(MesWorkSession $session, bool $includeLogs = false): array
    {
        return [
            'id' => (int) $session->id,
            'ulid' => $session->ulid,
            'company_id' => (int) $session->company_id,
            'branch_id' => $session->branch_id !== null ? (int) $session->branch_id : null,
            'production_order_id' => (int) $session->production_order_id,
            'bom_routing_operation_id' => $session->bom_routing_operation_id !== null ? (int) $session->bom_routing_operation_id : null,
            'work_center_id' => (int) $session->work_center_id,
            'operator_employee_id' => $session->operator_employee_id !== null ? (int) $session->operator_employee_id : null,
            'status' => $session->status,
            'started_at' => $session->started_at->toIso8601String(),
            'paused_at' => $session->paused_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'accumulated_active_seconds' => (int) $session->accumulated_active_seconds,
            'reported_good_qty' => (string) $session->reported_good_qty,
            'reported_scrap_qty' => (string) $session->reported_scrap_qty,
            'work_center' => $session->relationLoaded('workCenter')
                ? $this->serializeWorkCenter($session->workCenter)
                : null,
            'production_order' => $session->relationLoaded('productionOrder')
                ? $this->serializeOrder($session->productionOrder)
                : null,
            'logs' => $includeLogs && $session->relationLoaded('logs')
                ? $session->logs->map(fn (MesOperationLog $log): array => $this->serializeLog($log))->values()->all()
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLog(MesOperationLog $log): array
    {
        return [
            'id' => (int) $log->id,
            'ulid' => $log->ulid,
            'company_id' => (int) $log->company_id,
            'mes_work_session_id' => $log->mes_work_session_id !== null ? (int) $log->mes_work_session_id : null,
            'production_order_id' => (int) $log->production_order_id,
            'bom_routing_operation_id' => $log->bom_routing_operation_id !== null ? (int) $log->bom_routing_operation_id : null,
            'work_center_id' => (int) $log->work_center_id,
            'operator_employee_id' => $log->operator_employee_id !== null ? (int) $log->operator_employee_id : null,
            'client_event_uuid' => $log->client_event_uuid,
            'event_type' => $log->event_type,
            'payload_hash' => $log->payload_hash,
            'good_qty' => (string) $log->good_qty,
            'scrap_qty' => (string) $log->scrap_qty,
            'scrap_reason_code' => $log->scrap_reason_code,
            'scanned_gs1_raw' => $log->scanned_gs1_raw,
            'resolved_product_lot_id' => $log->resolved_product_lot_id !== null ? (int) $log->resolved_product_lot_id : null,
            'occurred_at' => $log->occurred_at->toIso8601String(),
            'created_by' => $log->created_by !== null ? (int) $log->created_by : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeWorkCenter(WorkCenter $center): array
    {
        return [
            'id' => (int) $center->id,
            'ulid' => $center->ulid,
            'code' => $center->code,
            'name' => $center->name,
            'branch_id' => $center->branch_id !== null ? (int) $center->branch_id : null,
            'company_id' => (int) $center->company_id,
            'setup_rate_per_hour' => (string) $center->setup_rate_per_hour,
            'run_rate_per_hour' => (string) $center->run_rate_per_hour,
            'overhead_rate_per_hour' => (string) $center->overhead_rate_per_hour,
            'is_active' => (bool) $center->is_active,
        ];
    }
}
