<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\CreateOvertimeRequestAction;
use App\Actions\Hr\OvertimeRequestWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\OvertimeRequestRequest;
use App\Http\Requests\Hr\OvertimeRequestUpdateRequest;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Services\Hr\OvertimeMultiplierCalculator;
use App\Support\Company\CompanyQueryScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Pengajuan lembur untuk HR/admin (T3A-PR3b #1044). Permission: hr_overtime*.
 *
 * Isolasi cabang dicek SEBELUM FormRequest agar tidak menjadi oracle lintas cabang.
 * Kunci payroll dicek di dalam transaksi + lockForUpdate di setiap aksi mutasi.
 */
class OvertimeRequestController extends Controller
{
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(
        private readonly OvertimeMultiplierCalculator $calculator,
        private readonly CreateOvertimeRequestAction $createOvertime,
        private readonly OvertimeRequestWorkflowAction $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchScope($this->scalarInt($request->query('branch_id')));
        $status = $request->query('status');
        $search = $this->scalarString($request->query('search'));
        $startDate = $this->dateString($request->query('start_date'));
        $endDate = $this->dateString($request->query('end_date'));
        $perPage = min(max($this->scalarInt($request->query('per_page')) ?? 15, 1), 100);

        $items = OvertimeRequest::query()
            ->with(['employee' => fn ($employee) => $employee->select(['id', 'name'])->withMin('employments', 'hire_date'), 'branch:id,name'])
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when(
                is_string($status) && $status !== '',
                fn ($query) => $query->where('status', $status),
            )
            ->when($search !== null, function ($query) use ($search): void {
                $like = '%' . addcslashes($search, '\\%_') . '%';

                $query->where(function ($inner) use ($like): void {
                    $inner->where('request_number', 'like', $like)
                        ->orWhere('reason', 'like', $like)
                        ->orWhereHas('employee', fn ($employee) => $employee->where('name', 'like', $like));
                });
            })
            ->when($startDate !== null, fn ($query) => $query->whereDate('overtime_date', '>=', $startDate))
            ->when($endDate !== null, fn ($query) => $query->whereDate('overtime_date', '<=', $endDate))
            ->orderByDesc('overtime_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        // Cek cabang caller dulu (sebelum validasi) agar tidak jadi oracle lintas cabang.
        $this->abortUnlessBranchInScope($this->scalarInt($request->input('branch_id')));
        $this->abortUnlessEmployeeInScope($this->scalarInt($request->input('employee_id')));
        $this->abortUnlessEmployeeInTenantScope($request, $request->input('employee_id'));
        $this->abortUnlessCompanyInScope($request, $this->scalarInt($request->input('company_id')));

        $validated = Validator::make(
            $request->all(),
            (new OvertimeRequestRequest)->rules(),
        )->validate();

        $employee = Employee::query()->with('currentEmployment')->find($validated['employee_id']);
        $employment = $employee?->currentEmployment;

        if ($employment === null || (int) $employment->branch_id !== (int) $validated['branch_id']) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_no_branch_assignment',
                'hr.overtime_no_branch_assignment',
            );
        }

        $overtime = $this->createOvertime->execute(
            employeeId: (int) $validated['employee_id'],
            branchId: (int) $validated['branch_id'],
            companyId: $this->activeCompanyId($request),
            validated: $validated,
            createdBy: Auth::id(),
        );

        return response()->json(['data' => $overtime], 201);
    }

    public function show(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        $overtimeRequest->loadMissing(['employee:id,name', 'branch:id,name']);

        return response()->json(['data' => $overtimeRequest]);
    }

    public function update(Request $request, OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        $validated = Validator::make($request->all(), (new OvertimeRequestUpdateRequest)->rules())->validate();

        $updated = DB::transaction(function () use ($overtimeRequest, $validated): OvertimeRequest {
            $locked = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtimeRequest->getKey());

            $this->assertEditable($locked);

            $calc = $this->calculator->calculate(
                CarbonImmutable::parse($validated['overtime_date']),
                (string) $validated['start_time'],
                (string) $validated['end_time'],
                (bool) ($validated['is_overnight'] ?? false),
                (string) $validated['day_type'],
            );

            $locked->update([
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

            return $locked->refresh();
        });

        return response()->json(['data' => $updated]);
    }

    public function destroy(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return DB::transaction(function () use ($overtimeRequest): JsonResponse {
            $locked = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtimeRequest->getKey());

            $this->assertEditable($locked);

            return $this->destroyModel($locked);
        });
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

        $validated = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'max:1000'],
        ])->validate();

        return response()->json([
            'data' => $this->workflow->reject($overtimeRequest, $request->user(), $validated['reason']),
        ]);
    }

    public function cancel(OvertimeRequest $overtimeRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($overtimeRequest->branch_id);

        return response()->json(['data' => $this->workflow->cancel($overtimeRequest)]);
    }

    /**
     * Record perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Ubah/hapus hanya untuk draft yang belum dikunci payroll.
     */
    private function assertEditable(OvertimeRequest $overtime): void
    {
        if ($overtime->is_locked_by_payroll) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_locked_by_payroll',
                'hr.overtime_locked_by_payroll',
            );
        }

        if ($overtime->status !== OvertimeRequest::STATUS_DRAFT) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }
    }

    /**
     * Caller terikat cabang: karyawan harus berpenempatan di cabang itu (404, sebelum validasi).
     * Caller unscoped dicek setelah validasi (lihat store()).
     */
    private function abortUnlessEmployeeInScope(?int $employeeId): void
    {
        $scoped = $this->resolveBranchScope(null);

        if ($scoped === null || $employeeId === null) {
            return;
        }

        $employeeBranchId = Employee::query()
            ->with('currentEmployment')
            ->find($employeeId)
            ?->currentEmployment?->branch_id;

        if ($employeeBranchId === null || (int) $employeeBranchId !== $scoped) {
            abort(404);
        }
    }

    /**
     * Sanitasi input non-scalar dan notasi ilmiah (`1e5`) agar tidak menjadi 500 atau salah baca.
     */
    private function scalarInt(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        // Paritas dengan rule `integer` Laravel (`true` -> 1) agar tidak ada parser differential.
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * String filter aman: hanya scalar non-bool, di-trim, maks 100 karakter; kosong = null.
     */
    private function scalarString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_substr(trim($value), 0, 100);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Tanggal filter harus `Y-m-d` valid; selain itu diabaikan (bukan 500).
     */
    private function dateString(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed?->format('Y-m-d') === $value ? $value : null;
    }
}
