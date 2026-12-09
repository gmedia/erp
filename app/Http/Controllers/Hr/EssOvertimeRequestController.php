<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\CreateOvertimeRequestAction;
use App\Actions\Hr\OvertimeRequestWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\OvertimeScheduleRules;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;

/**
 * Self-service lembur (ESS, T3A-PR3b #1044). Permission: ess.
 *
 * Karyawan selalu diresolusi dari sesi di server (`$request->user()->employee`).
 * `employee_id` dari klien diabaikan; pengajuan milik karyawan lain menghasilkan 404.
 */
class EssOvertimeRequestController extends Controller
{
    public function __construct(
        private readonly CreateOvertimeRequestAction $createOvertime,
        private readonly OvertimeRequestWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $perPage = is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15;
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        $items = OvertimeRequest::query()
            ->where('employee_id', $employee->id)
            ->when($search !== '', fn ($query) => $query->where(
                fn ($inner) => $inner->where('request_number', 'like', "%{$search}%")->orWhere('reason', 'like', "%{$search}%"),
            ))
            ->orderByDesc('overtime_date')
            ->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100));

        // Resource collection menyertakan `meta` paginasi yang dibaca SPA (useCrudQuery).
        return JsonResource::collection($items)->response();
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $validated = Validator::make(
            $request->all(),
            OvertimeScheduleRules::rules() + ['reason' => ['required', 'string', 'max:1000']],
        )->validate();

        $employment = $employee->currentEmployment;

        if ($employment === null || $employment->branch_id === null) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_no_branch_assignment',
                'hr.overtime_no_branch_assignment',
            );
        }

        $overtime = $this->createOvertime->execute(
            employeeId: $employee->id,
            branchId: (int) $employment->branch_id,
            companyId: $employment->company_id,
            validated: $validated,
            createdBy: $request->user()?->id,
        );

        return response()->json(['data' => $overtime], 201);
    }

    public function submit(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->ownedByCurrentEmployee($request, $overtimeRequest);

        return response()->json(['data' => $this->workflow->submit($overtimeRequest)]);
    }

    public function cancel(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->ownedByCurrentEmployee($request, $overtimeRequest);

        $this->workflow->assertNotLockedByPayroll($overtimeRequest);

        // ESS hanya boleh membatalkan pengajuan yang belum disetujui (#1180); yang sudah disetujui lewat HR.
        if (! in_array($overtimeRequest->status, [OvertimeRequest::STATUS_DRAFT, OvertimeRequest::STATUS_PENDING_APPROVAL], true)) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }

        return response()->json(['data' => $this->workflow->cancel($overtimeRequest)]);
    }

    private function currentEmployee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        return $employee;
    }

    /**
     * 404 (bukan 403) agar ID pengajuan milik karyawan lain tidak terungkap.
     */
    private function ownedByCurrentEmployee(Request $request, OvertimeRequest $overtimeRequest): void
    {
        if ($overtimeRequest->employee_id !== $this->currentEmployee($request)->id) {
            abort(404);
        }
    }
}
