<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\SaveEmployeeLeaveBalanceRequest;
use App\Http\Resources\Hr\EmployeeLeaveBalanceResource;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Saldo cuti karyawan (T3A-PR3a, #1046). Branch-scoped: cabang karyawan (employment aktif)
 * dicek SEBELUM validasi payload (404 seragam, tanpa oracle).
 */
class EmployeeLeaveBalanceController extends Controller
{
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $year = $request->integer('year') ?: null;
        $employeeId = $request->integer('employee_id') ?: null;
        $leaveTypeId = $request->integer('leave_type_id') ?: null;

        $balances = EmployeeLeaveBalance::query()
            ->with(['employee:id,name', 'leaveType:id,ulid,code,name'])
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->whereHas(
                'employee.currentEmployment',
                fn (Builder $e) => $e->where('branch_id', $scopedBranchId),
            ))
            ->when($year !== null, fn (Builder $q) => $q->where('year', $year))
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->when($leaveTypeId !== null, fn (Builder $q) => $q->where('leave_type_id', $leaveTypeId))
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->paginate($perPage);

        return EmployeeLeaveBalanceResource::collection($balances)->response();
    }

    public function show(EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));

        return (new EmployeeLeaveBalanceResource($this->load($employeeLeaveBalance)))->response();
    }

    public function store(Request $request): JsonResponse
    {
        $employeeId = $request->input('employee_id');

        if (is_numeric($employeeId)) {
            $this->abortUnlessBranchInScope($this->branchOf((int) $employeeId));
        }

        $validated = $this->validatePayload($request, SaveEmployeeLeaveBalanceRequest::rulesFor(isCreate: true));

        $this->ensureUnique($validated['employee_id'], $validated['leave_type_id'], $validated['year']);

        $balance = EmployeeLeaveBalance::query()->create($this->withDefaults($validated));

        return (new EmployeeLeaveBalanceResource($this->load($balance)))->response()->setStatusCode(201);
    }

    public function update(Request $request, EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));

        if ($request->has('employee_id') && is_numeric($request->input('employee_id'))) {
            $this->abortUnlessBranchInScope($this->branchOf((int) $request->input('employee_id')));
        }

        $validated = $this->validatePayload($request, SaveEmployeeLeaveBalanceRequest::rulesFor(isCreate: false), $employeeLeaveBalance);

        $this->ensureUnique(
            (int) ($validated['employee_id'] ?? $employeeLeaveBalance->employee_id),
            (int) ($validated['leave_type_id'] ?? $employeeLeaveBalance->leave_type_id),
            (int) ($validated['year'] ?? $employeeLeaveBalance->year),
            $employeeLeaveBalance->id,
        );

        $employeeLeaveBalance->update($validated);

        return (new EmployeeLeaveBalanceResource($this->load($employeeLeaveBalance->refresh())))->response();
    }

    public function destroy(EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));

        if (bccomp((string) $employeeLeaveBalance->used_days, '0', 2) !== 0
            || bccomp((string) $employeeLeaveBalance->pending_days, '0', 2) !== 0) {
            throw ApiErrorException::translated(422, 'hr.leave_balance_in_use', 'hr.leave_balance_in_use');
        }

        return $this->destroyModel($employeeLeaveBalance);
    }

    /**
     * Validasi payload dengan aturan FormRequest, termasuk invariant used+pending <= entitled+carried.
     * Pada update, nilai yang tidak dikirim diambil dari record saat ini.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, array $rules, ?EmployeeLeaveBalance $current = null): array
    {
        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request, $current): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $entitled = $this->amount($request, 'entitled_days', $current?->entitled_days);
            $carried = $this->amount($request, 'carried_over_days', $current?->carried_over_days);
            $used = $this->amount($request, 'used_days', $current?->used_days);
            $pending = $this->amount($request, 'pending_days', $current?->pending_days);

            if (bccomp(bcadd($used, $pending, 2), bcadd($entitled, $carried, 2), 2) > 0) {
                $validator->errors()->add('used_days', __('hr.leave_balance_overconsumed'));
            }
        });

        return $validator->validate();
    }

    private function amount(Request $request, string $key, mixed $fallback): string
    {
        $raw = $request->input($key, $fallback);

        return $raw === null || $raw === '' ? '0.00' : bcadd((string) $raw, '0', 2);
    }

    private function branchOf(int $employeeId): ?int
    {
        $branchId = Employee::query()->whereKey($employeeId)->first()?->currentEmployment?->branch_id;

        return $branchId === null ? null : (int) $branchId;
    }

    private function ensureUnique(int $employeeId, int $leaveTypeId, int $year, ?int $ignoreId = null): void
    {
        $exists = EmployeeLeaveBalance::query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('year', $year)
            ->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ApiErrorException::translated(422, 'hr.leave_balance_duplicate', 'hr.leave_balance_duplicate');
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withDefaults(array $validated): array
    {
        return [
            ...$validated,
            'entitled_days' => $validated['entitled_days'] ?? '0.00',
            'carried_over_days' => $validated['carried_over_days'] ?? '0.00',
            'used_days' => $validated['used_days'] ?? '0.00',
            'pending_days' => $validated['pending_days'] ?? '0.00',
        ];
    }

    private function load(EmployeeLeaveBalance $balance): EmployeeLeaveBalance
    {
        return $balance->load(['employee:id,name', 'leaveType:id,ulid,code,name']);
    }
}
