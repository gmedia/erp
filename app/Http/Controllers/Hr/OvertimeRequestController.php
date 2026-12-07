<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\GenerateOvertimeRequestNumberAction;
use App\Actions\Hr\OvertimeRequestWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\OvertimeRequestRequest;
use App\Models\OvertimeRequest;
use App\Services\Hr\OvertimeMultiplierCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Pengajuan lembur untuk HR/admin (T3A-PR3b #1044). Permission: hr_overtime*.
 *
 * Isolasi cabang dicek SEBELUM FormRequest agar tidak menjadi oracle lintas cabang.
 */
class OvertimeRequestController extends Controller
{
    use ResolvesBranchScope;

    public function __construct(
        private readonly OvertimeMultiplierCalculator $calculator,
        private readonly GenerateOvertimeRequestNumberAction $numbers,
        private readonly OvertimeRequestWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchScope($this->scalarInt($request->query('branch_id')));
        $status = $request->query('status');

        $items = OvertimeRequest::query()
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when(
                is_string($status) && $status !== '',
                fn ($query) => $query->where('status', $status),
            )
            ->orderByDesc('overtime_date')
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        // Cek cabang dulu (sebelum validasi FormRequest) agar tidak jadi oracle lintas cabang.
        $this->abortUnlessBranchAllowed($this->scalarInt($request->input('branch_id')));

        $validated = $this->validatePayload($request);

        $calc = $this->calculate($validated);

        $overtime = OvertimeRequest::query()->create([
            'request_number' => $this->numbers->execute(
                (int) $validated['branch_id'],
                CarbonImmutable::parse($validated['overtime_date']),
                isset($validated['company_id']) ? (int) $validated['company_id'] : null,
            ),
            'employee_id' => $validated['employee_id'],
            'branch_id' => $validated['branch_id'],
            'company_id' => $validated['company_id'] ?? null,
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
            'created_by' => Auth::id(),
        ]);

        return response()->json(['data' => $overtime], 201);
    }

    public function show(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return response()->json(['data' => $overtimeRequest]);
    }

    public function update(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        if ($overtimeRequest->status !== OvertimeRequest::STATUS_DRAFT) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }

        $validated = $this->validatePayload($request);
        $calc = $this->calculate($validated);

        $overtimeRequest->update([
            'overtime_date' => $validated['overtime_date'],
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'is_overnight' => (bool) ($validated['is_overnight'] ?? false),
            'day_type' => $validated['day_type'],
            'duration_minutes' => $calc['duration_minutes'],
            'multiplier_hours' => $calc['multiplier_hours'],
            'hourly_divisor_snapshot' => $calc['hourly_divisor'],
            'reason' => $validated['reason'],
        ]);

        return response()->json(['data' => $overtimeRequest->refresh()]);
    }

    public function destroy(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        if ($overtimeRequest->status !== OvertimeRequest::STATUS_DRAFT) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }

        return $this->destroyModel($overtimeRequest);
    }

    public function submit(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return response()->json(['data' => $this->workflow->submit($overtimeRequest)]);
    }

    public function approve(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return response()->json([
            'data' => $this->workflow->approve($overtimeRequest, $request->user()),
        ]);
    }

    public function reject(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        $reason = $request->input('reason');

        if (! is_string($reason) || trim($reason) === '') {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }

        return response()->json([
            'data' => $this->workflow->reject($overtimeRequest, $request->user(), $reason),
        ]);
    }

    public function cancel(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return response()->json(['data' => $this->workflow->cancel($overtimeRequest)]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{duration_minutes: int, multiplier_hours: string, hourly_divisor: int}
     */
    private function calculate(array $validated): array
    {
        return $this->calculator->calculate(
            CarbonImmutable::parse($validated['overtime_date']),
            (string) $validated['start_time'],
            (string) $validated['end_time'],
            (bool) ($validated['is_overnight'] ?? false),
            (string) $validated['day_type'],
        );
    }

    /**
     * Jalankan validasi OvertimeRequestRequest pada request yang sedang diproses.
     *
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request): array
    {
        return Validator::make(
            $request->all(),
            (new OvertimeRequestRequest)->rules(),
        )->validate();
    }

    private function abortUnlessBranchAllowed(?int $branchId): void
    {
        $scoped = $this->resolveBranchScope(null);

        if ($scoped !== null && $branchId !== $scoped) {
            abort(404);
        }
    }

    /**
     * Sanitasi input non-scalar (array/objek) agar tidak menjadi 500.
     */
    private function scalarInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
