<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\GenerateOvertimeRequestNumberAction;
use App\Actions\Hr\OvertimeRequestWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\OvertimeRateConfig;
use App\Models\OvertimeRequest;
use App\Services\Hr\OvertimeMultiplierCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Self-service lembur (ESS, T3A-PR3b #1044). Permission: ess.
 *
 * Karyawan selalu diresolusi dari sesi di server (`$request->user()->employee`).
 * `employee_id` dari klien diabaikan; pengajuan milik karyawan lain menghasilkan 404.
 */
class EssOvertimeRequestController extends Controller
{
    public function __construct(
        private readonly OvertimeMultiplierCalculator $calculator,
        private readonly GenerateOvertimeRequestNumberAction $numbers,
        private readonly OvertimeRequestWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $items = OvertimeRequest::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('overtime_date')
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $validated = Validator::make($request->all(), [
            'overtime_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'is_overnight' => ['sometimes', 'boolean'],
            'day_type' => ['required', 'string', Rule::in(OvertimeRateConfig::DAY_TYPES)],
            'reason' => ['required', 'string', 'max:1000'],
        ])->validate();

        $calc = $this->calculator->calculate(
            CarbonImmutable::parse($validated['overtime_date']),
            (string) $validated['start_time'],
            (string) $validated['end_time'],
            (bool) ($validated['is_overnight'] ?? false),
            (string) $validated['day_type'],
        );

        $branchId = $employee->currentEmployment?->branch_id;

        if ($branchId === null) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_no_branch_assignment',
                'hr.overtime_no_branch_assignment',
            );
        }

        $overtime = OvertimeRequest::query()->create([
            'request_number' => $this->numbers->execute(
                $branchId,
                CarbonImmutable::parse($validated['overtime_date']),
                null,
            ),
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'overtime_date' => $validated['overtime_date'],
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'is_overnight' => (bool) ($validated['is_overnight'] ?? false),
            'day_type' => $validated['day_type'],
            'duration_minutes' => $calc['duration_minutes'],
            'multiplier_hours' => $calc['multiplier_hours'],
            'hourly_divisor_snapshot' => $calc['hourly_divisor'],
            'reason' => $validated['reason'],
            'status' => OvertimeRequest::STATUS_DRAFT,
            'created_by' => $request->user()?->id,
        ]);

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
