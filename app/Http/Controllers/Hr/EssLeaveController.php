<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\CreateLeaveRequestAction;
use App\Actions\Hr\LeaveRequestWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ParsesStrictPositiveInt;
use App\Http\Requests\Hr\SaveLeaveRequestRequest;
use App\Http\Resources\Hr\EmployeeLeaveBalanceResource;
use App\Http\Resources\Hr\LeaveRequestResource;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Self-service cuti karyawan (ESS, T3A-PR3a, #1046).
 *
 * Identitas karyawan SELALU dari `$request->user()->employee` di server, tidak pernah dari payload.
 * Pengajuan milik karyawan lain dibalas 404 (tidak membocorkan keberadaannya).
 */
class EssLeaveController extends Controller
{
    use ParsesStrictPositiveInt;

    /** @var list<string> */
    private const RELATIONS = ['employee:id,name', 'branch:id,name', 'leaveType:id,ulid,code,name,requires_attachment'];

    public function __construct(
        private readonly CreateLeaveRequestAction $create,
        private readonly LeaveRequestWorkflowAction $workflow,
    ) {}

    public function balances(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $year = $this->intQuery($request, 'year') ?? (int) now()->year;

        $balances = EmployeeLeaveBalance::query()
            ->with(['leaveType:id,ulid,code,name'])
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->orderBy('id')
            ->get();

        return EmployeeLeaveBalanceResource::collection($balances)->response();
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $perPage = min(max($this->intQuery($request, 'per_page') ?? 15, 1), 100);
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        $leaves = LeaveRequest::query()
            ->with(self::RELATIONS)
            ->where('employee_id', $employee->id)
            ->when($search !== '', fn ($query) => $query->where(
                fn ($inner) => $inner->where('request_number', 'like', "%{$search}%")->orWhere('reason', 'like', "%{$search}%"),
            ))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return LeaveRequestResource::collection($leaves)->response();
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $validated = Validator::make($request->all(), SaveLeaveRequestRequest::rulesForSelfService())->validate();

        $leave = $this->create->execute($employee->load('currentEmployment'), $validated, $request->user()?->id);

        return $this->present($leave, 201);
    }

    public function submit(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->ensureOwnedBy($request, $leaveRequest);

        return $this->present($this->workflow->submit($leaveRequest));
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->ensureOwnedBy($request, $leaveRequest);

        if ($leaveRequest->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'hr.leave_locked_by_payroll', 'hr.leave_locked_by_payroll');
        }

        // ESS hanya boleh membatalkan pengajuan yang belum disetujui (#1180). Pembatalan cuti yang sudah
        // disetujui (mengembalikan saldo) hanya lewat HR (`LeaveRequestController::cancel`).
        if (! in_array($leaveRequest->status, [LeaveRequest::STATUS_DRAFT, LeaveRequest::STATUS_PENDING_APPROVAL], true)) {
            throw ApiErrorException::translated(422, 'hr.leave_not_cancellable', 'hr.leave_not_cancellable');
        }

        return $this->present($this->workflow->cancel($leaveRequest));
    }

    /**
     * Karyawan login. Tanpa profil karyawan, tidak ada data cuti untuk diakses (404).
     */
    private function currentEmployee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        return $employee;
    }

    /**
     * 404 lintas kepemilikan: pengajuan orang lain diperlakukan sama seperti tidak ada.
     */
    private function ensureOwnedBy(Request $request, LeaveRequest $leaveRequest): void
    {
        $employee = $this->currentEmployee($request);

        if ((int) $leaveRequest->employee_id !== (int) $employee->id) {
            abort(404);
        }
    }

    private function present(LeaveRequest $leave, int $status = 200): JsonResponse
    {
        $leave->load(self::RELATIONS);

        return (new LeaveRequestResource($leave))->response()->setStatusCode($status);
    }
}
