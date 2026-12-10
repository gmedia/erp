<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\CashAdvance;
use App\Models\Concerns\HasPublicUlid;
use App\Models\ExpenseClaim;
use App\Models\IntercompanyTransaction;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\PettyCashTransaction;
use App\Models\ProductionOrder;
use App\Models\ProjectTimesheet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use Illuminate\Http\JsonResponse;

class EntityApprovalHistoryController extends Controller
{
    /**
     * Get the approval history for a specific entity.
     * Maps the entity mapping to the actual model class.
     */
    public function index(string $entityType, string $entityId): JsonResponse
    {
        $entityMap = [
            'asset' => Asset::class,
            'purchase_order' => PurchaseOrder::class,
            'purchase_request' => PurchaseRequest::class,
            'leave_request' => LeaveRequest::class,
            'overtime_request' => OvertimeRequest::class,
            'payroll_run' => PayrollRun::class,
            'petty_cash_transaction' => PettyCashTransaction::class,
            'cash_advance' => CashAdvance::class,
            'expense_claim' => ExpenseClaim::class,
            'production_order' => ProductionOrder::class,
            'project_timesheet' => ProjectTimesheet::class,
            'intercompany_transaction' => IntercompanyTransaction::class,
        ];

        if (! isset($entityMap[$entityType])) {
            throw ApiErrorException::translated(
                400,
                'entity_approval_history.entity_type_not_supported',
                'entity_approval_history_api.entity_type_not_supported',
            );
        }

        $modelClass = $entityMap[$entityType];
        $modelInstance = app($modelClass);

        // Resolusi route binding yang sadar ULID: fallback id numerik hanya
        // berlaku bila config('ulid.numeric_route_fallback') aktif. Segmen URL
        // mentah tidak boleh diteruskan ke query — MariaDB meng-coerce '01...'
        // menjadi id 1 sehingga riwayat entity lain bocor (IDOR).
        $usesPublicUlid = in_array(HasPublicUlid::class, class_uses_recursive($modelClass), true)
            || $modelInstance->getRouteKeyName() === 'ulid';

        $instance = $usesPublicUlid
            ? $modelInstance->resolveRouteBinding($entityId)
            : ($modelInstance->resolveRouteBinding($entityId) ?? $modelInstance->find($entityId));

        if (! $instance) {
            throw ApiErrorException::translated(
                404,
                'entity_state.entity_not_found',
                'entity_state_api.entity_not_found',
            );
        }

        $history = ApprovalRequest::with([
            'submitter:id,name,email',
            'steps' => function ($query) {
                // Order steps by order and ID
                $query->orderBy('step_order', 'asc')->orderBy('id', 'asc');
            },
            'steps.actor:id,name,email',
            'steps.delegator:id,name,email',
            'steps.flowStep', // Include the configuration logic if needed
        ])
            ->where('approvable_type', $modelClass)
            ->where('approvable_id', $instance->getKey())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'data' => $history,
        ]);
    }
}
