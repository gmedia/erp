<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\CreateLeaveRequestAction;
use App\Actions\Hr\LeaveRequestWorkflowAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ParsesStrictPositiveInt;
use App\Http\Requests\Hr\SaveLeaveRequestRequest;
use App\Http\Resources\Hr\LeaveRequestResource;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Pengajuan cuti HR (T3A-PR3a, #1046). URL publik memakai `ulid` (Rule 10).
 *
 * Urutan wajib: cek cabang (404) → kunci payroll (422) → validasi payload (422).
 * Transisi (submit/approve/reject/cancel) memakai LeaveRequestWorkflowAction.
 */
class LeaveRequestController extends Controller
{
    use EnforcesEmployeeScope;
    use ParsesStrictPositiveInt;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /** @var list<string> */
    private const RELATIONS = ['employee:id,name', 'branch:id,name', 'leaveType:id,ulid,code,name,requires_attachment'];

    public function __construct(
        private readonly CreateLeaveRequestAction $create,
        private readonly LeaveRequestWorkflowAction $workflow,
        private readonly PromoteChunkedUploadAction $promote,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($this->intQuery($request, 'per_page') ?? 15, 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $status = $this->stringParam($request, 'status');
        $employeeId = $this->intQuery($request, 'employee_id');
        $leaveTypeId = $this->intQuery($request, 'leave_type_id');
        $search = $this->stringParam($request, 'search');
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $leaves = LeaveRequest::query()
            ->with(self::RELATIONS)
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->when($status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->when($leaveTypeId !== null, fn (Builder $q) => $q->where('leave_type_id', $leaveTypeId))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->where('request_number', 'like', $term)
                ->orWhere('reason', 'like', $term)
                ->orWhereHas('employee', fn (Builder $e) => $e->where('name', 'like', $term))))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return LeaveRequestResource::collection($leaves)->response();
    }

    public function show(LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);

        return $this->present($leaveRequest);
    }

    public function store(Request $request): JsonResponse
    {
        $employeeId = $this->scalarPositiveInt($request->input('employee_id'));

        if ($employeeId !== null) {
            $this->abortUnlessBranchInScope($this->branchOf($employeeId));
            $this->abortUnlessEmployeeInTenantScope($request, $employeeId);
        }

        $validated = $this->validatePayload($request, SaveLeaveRequestRequest::rulesFor(isCreate: true));

        $employee = Employee::query()->with('currentEmployment')->findOrFail((int) $validated['employee_id']);

        // Defense-in-depth: cabang employee hasil resolve wajib tetap dalam cakupan pengguna.
        $this->abortUnlessBranchInScope($employee->currentEmployment?->branch_id);
        $this->abortUnlessEmployeeInTenantScope($request, $employee->id);

        $leave = $this->create->execute($employee, $validated, $request->user()?->id);

        return $this->present($leave, 201);
    }

    public function update(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);
        $this->ensureDraft($leaveRequest);

        $validated = $this->validatePayload($request, SaveLeaveRequestRequest::rulesFor(isCreate: false), $leaveRequest);

        return DB::transaction(function () use ($leaveRequest, $validated): JsonResponse {
            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);
            $this->ensureDraft($locked);

            $start = (string) ($validated['start_date'] ?? $locked->start_date->format('Y-m-d'));
            $end = (string) ($validated['end_date'] ?? $locked->end_date->format('Y-m-d'));
            $halfDay = (bool) ($validated['is_half_day'] ?? $locked->is_half_day);

            $attributes = [
                'leave_type_id' => $validated['leave_type_id'] ?? $locked->leave_type_id,
                'start_date' => $start,
                'end_date' => $end,
                'is_half_day' => $halfDay,
                'total_days' => CreateLeaveRequestAction::calculateTotalDays($start, $end, $halfDay),
                'reason' => $validated['reason'] ?? $locked->reason,
            ];

            if (! empty($validated['attachment_upload_id'])) {
                $attributes['attachment_path'] = $this->promote->execute((string) $validated['attachment_upload_id'], 'leave_attachment');
            }

            $locked->update($attributes);

            return $this->present($locked->refresh());
        });
    }

    public function destroy(LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);
        $this->ensureDraft($leaveRequest);

        return DB::transaction(function () use ($leaveRequest): JsonResponse {
            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);
            $this->ensureDraft($locked);

            return $this->destroyModel($locked);
        });
    }

    public function submit(LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);

        return $this->present($this->workflow->submit($leaveRequest));
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);

        return $this->present($this->workflow->approve($leaveRequest, (int) $request->user()?->id));
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);

        $validated = $this->validatePayload($request, [
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->present($this->workflow->reject($leaveRequest, (int) $request->user()?->id, (string) $validated['reason']));
    }

    public function cancel(LeaveRequest $leaveRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaveRequest->branch_id);
        $this->ensureNotLocked($leaveRequest);

        return $this->present($this->workflow->cancel($leaveRequest));
    }

    /**
     * Record perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function present(LeaveRequest $leave, int $status = 200): JsonResponse
    {
        $leave->load(self::RELATIONS);

        return (new LeaveRequestResource($leave))->response()->setStatusCode($status);
    }

    private function ensureNotLocked(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'hr.leave_locked_by_payroll', 'hr.leave_locked_by_payroll');
        }
    }

    private function ensureDraft(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->status !== LeaveRequest::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'hr.leave_not_draft', 'hr.leave_not_draft');
        }
    }

    private function branchOf(int $employeeId): ?int
    {
        $branchId = Employee::query()->whereKey($employeeId)->first()?->currentEmployment?->branch_id;

        return $branchId === null ? null : (int) $branchId;
    }

    /**
     * Validasi payload. Pada update, rentang tanggal efektif (gabungan nilai baru + saat ini)
     * diperiksa di after() dan dilewati bila rule dasar sudah gagal.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, array $rules, ?LeaveRequest $current = null): array
    {
        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request, $current): void {
            if ($validator->errors()->isNotEmpty() || $current === null) {
                return;
            }

            $start = (string) $request->input('start_date', $current->start_date->format('Y-m-d'));
            $end = (string) $request->input('end_date', $current->end_date->format('Y-m-d'));

            if ($end < $start) {
                $validator->errors()->add('end_date', __('hr.leave_invalid_date_range'));
            }
        });

        return $validator->validate();
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }
}
