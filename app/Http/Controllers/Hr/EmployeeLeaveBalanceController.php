<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ParsesStrictPositiveInt;
use App\Http\Requests\Hr\SaveEmployeeLeaveBalanceRequest;
use App\Http\Resources\Hr\EmployeeLeaveBalanceResource;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Saldo cuti karyawan (T3A-PR3a, #1046). Branch-scoped: cabang karyawan (employment aktif)
 * dicek SEBELUM validasi payload (404 seragam, tanpa oracle).
 */
class EmployeeLeaveBalanceController extends Controller
{
    use EnforcesEmployeeScope;
    use ParsesStrictPositiveInt;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($this->intQuery($request, 'per_page') ?? 15, 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $year = $this->intQuery($request, 'year');
        $employeeId = $this->intQuery($request, 'employee_id');
        $leaveTypeId = $this->intQuery($request, 'leave_type_id');
        $search = $this->stringParam($request, 'search');
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $balances = EmployeeLeaveBalance::query()
            ->with(['employee:id,name', 'leaveType:id,ulid,code,name'])
            ->whereHas('employee', fn (Builder $e) => $this->applyEmployeeTenantScope($e, $request))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->whereHas(
                'employee.currentEmployment',
                fn (Builder $e) => $e->where('branch_id', $scopedBranchId),
            ))
            ->when($year !== null, fn (Builder $q) => $q->where('year', $year))
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->when($leaveTypeId !== null, fn (Builder $q) => $q->where('leave_type_id', $leaveTypeId))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->whereHas('employee', fn (Builder $e) => $e->where('name', 'like', $term))
                ->orWhereHas('leaveType', fn (Builder $t) => $t->where('name', 'like', $term))))
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->paginate($perPage);

        return EmployeeLeaveBalanceResource::collection($balances)->response();
    }

    public function show(Request $request, EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessEmployeeInTenantScope($request, $employeeLeaveBalance->employee_id);
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));

        return (new EmployeeLeaveBalanceResource($this->load($employeeLeaveBalance)))->response();
    }

    public function store(Request $request): JsonResponse
    {
        $employeeId = $this->scalarPositiveInt($request->input('employee_id'));

        if ($employeeId !== null) {
            $this->abortUnlessBranchInScope($this->branchOf($employeeId));
            $this->abortUnlessEmployeeInTenantScope($request, $employeeId);
        }

        $validated = $this->validatePayload($request, SaveEmployeeLeaveBalanceRequest::rulesFor(isCreate: true));

        // Defense-in-depth: employee hasil resolve wajib tetap dalam cakupan cabang pengguna.
        $this->abortUnlessBranchInScope($this->branchOf((int) $validated['employee_id']));
        $this->abortUnlessEmployeeInTenantScope($request, (int) $validated['employee_id']);

        $this->ensureUnique($validated['employee_id'], $validated['leave_type_id'], $validated['year']);

        $balance = EmployeeLeaveBalance::query()->create($this->withDefaults($validated));

        return (new EmployeeLeaveBalanceResource($this->load($balance)))->response()->setStatusCode(201);
    }

    public function update(Request $request, EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));
        $this->abortUnlessEmployeeInTenantScope($request, $employeeLeaveBalance->employee_id);

        if ($request->has('employee_id')) {
            $targetEmployeeId = $this->scalarPositiveInt($request->input('employee_id'));

            if ($targetEmployeeId !== null) {
                $this->abortUnlessBranchInScope($this->branchOf($targetEmployeeId));
                $this->abortUnlessEmployeeInTenantScope($request, $targetEmployeeId);
            }
        }

        $validated = $this->validatePayload($request, SaveEmployeeLeaveBalanceRequest::rulesFor(isCreate: false), $employeeLeaveBalance);

        if (isset($validated['employee_id'])) {
            $this->abortUnlessBranchInScope($this->branchOf((int) $validated['employee_id']));
            $this->abortUnlessEmployeeInTenantScope($request, (int) $validated['employee_id']);
        }

        return DB::transaction(function () use ($employeeLeaveBalance, $validated): JsonResponse {
            /** @var EmployeeLeaveBalance $locked */
            $locked = EmployeeLeaveBalance::query()->whereKey($employeeLeaveBalance->id)->lockForUpdate()->firstOrFail();

            $this->ensureUnique(
                (int) ($validated['employee_id'] ?? $locked->employee_id),
                (int) ($validated['leave_type_id'] ?? $locked->leave_type_id),
                (int) ($validated['year'] ?? $locked->year),
                $locked->id,
            );

            $this->ensureNotOverconsumed($validated, $locked);

            $locked->update($validated);

            return (new EmployeeLeaveBalanceResource($this->load($locked->refresh())))->response();
        });
    }

    public function destroy(Request $request, EmployeeLeaveBalance $employeeLeaveBalance): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->branchOf($employeeLeaveBalance->employee_id));
        $this->abortUnlessEmployeeInTenantScope($request, $employeeLeaveBalance->employee_id);

        return DB::transaction(function () use ($employeeLeaveBalance): JsonResponse {
            /** @var EmployeeLeaveBalance $locked */
            $locked = EmployeeLeaveBalance::query()->whereKey($employeeLeaveBalance->id)->lockForUpdate()->firstOrFail();

            if (bccomp((string) $locked->used_days, '0', 2) !== 0
                || bccomp((string) $locked->pending_days, '0', 2) !== 0) {
                throw ApiErrorException::translated(422, 'hr.leave_balance_in_use', 'hr.leave_balance_in_use');
            }

            return $this->destroyModel($locked);
        });
    }

    /**
     * Pemeriksaan invariant ulang pada baris terkunci (nilai payload menang, sisanya dari baris).
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensureNotOverconsumed(array $validated, EmployeeLeaveBalance $locked): void
    {
        $entitled = bcadd((string) ($validated['entitled_days'] ?? $locked->entitled_days), '0', 2);
        $carried = bcadd((string) ($validated['carried_over_days'] ?? $locked->carried_over_days), '0', 2);
        $used = bcadd((string) ($validated['used_days'] ?? $locked->used_days), '0', 2);
        $pending = bcadd((string) ($validated['pending_days'] ?? $locked->pending_days), '0', 2);

        if (bccomp(bcadd($used, $pending, 2), bcadd($entitled, $carried, 2), 2) > 0) {
            throw ApiErrorException::translated(422, 'hr.leave_balance_overconsumed', 'hr.leave_balance_overconsumed');
        }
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

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }
}
