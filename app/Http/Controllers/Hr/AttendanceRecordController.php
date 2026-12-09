<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\AttendanceRecordPayload;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\BulkAttendanceRecordRequest;
use App\Http\Requests\Hr\MonthlyAttendanceSummaryRequest;
use App\Http\Requests\Hr\StoreAttendanceRecordRequest;
use App\Http\Requests\Hr\UpdateAttendanceRecordRequest;
use App\Http\Resources\Hr\AttendanceRecordResource;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceRecordController extends Controller
{
    use EnforcesBranchRecordScope;
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /** Relasi yang ditampilkan di tabel/detail (nama karyawan, cabang, shift). */
    private const LIST_RELATIONS = ['employee', 'branch', 'workShift'];

    public function __construct(private readonly AttendanceRecordPayload $payloadBuilder) {}

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope($this->scalarInt($request->query('branch_id')));
        $employeeId = $this->scalarInt($request->query('employee_id'));
        $month = $this->scalarString($request->query('month'));
        $status = $this->scalarString($request->query('status'));
        $search = $this->scalarString($request->query('search'));
        $startDate = $this->scalarString($request->query('start_date'));
        $endDate = $this->scalarString($request->query('end_date'));
        $perPage = min(max((int) $this->scalarString($request->query('per_page', '15')), 1), 100);

        $query = AttendanceRecord::query()->with(self::LIST_RELATIONS)
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->when($allowedBranchId !== null, fn ($q) => $q->where('branch_id', $allowedBranchId))
            ->when($employeeId !== null, fn ($q) => $q->where('employee_id', $employeeId))
            ->when(
                in_array($status, ['present', 'late', 'absent', 'leave', 'holiday', 'half_day'], true),
                fn ($q) => $q->where('status', $status),
            )
            ->when($search !== null && $search !== '', function ($q) use ($search) {
                $q->whereHas('employee', fn ($employee) => $employee
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('employee_id', 'like', "%{$search}%"));
            })
            ->when($this->isIsoDate($startDate), fn ($q) => $q->whereDate('attendance_date', '>=', $startDate))
            ->when($this->isIsoDate($endDate), fn ($q) => $q->whereDate('attendance_date', '<=', $endDate))
            ->when($month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1, function ($q) use ($month) {
                [$year, $mon] = explode('-', $month);
                $q->whereYear('attendance_date', (int) $year)->whereMonth('attendance_date', (int) $mon);
            })
            ->orderByDesc('attendance_date');

        return AttendanceRecordResource::collection($query->paginate($perPage))->response();
    }

    public function show(AttendanceRecord $attendanceRecord): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($attendanceRecord->branch_id, $this->resolveBranchScope(null));

        return (new AttendanceRecordResource($attendanceRecord->load(self::LIST_RELATIONS)))->response();
    }

    public function store(StoreAttendanceRecordRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureEmployeeInAllowedBranch((int) $validated['employee_id'], $allowedBranchId);
        $this->abortUnlessEmployeeInTenantScope($request, $validated['employee_id'], withBranch: false);
        $this->stampActiveCompany($request, $validated);

        $attributes = $this->payloadBuilder->build($validated) + ['created_by' => $request->user()?->id];
        $record = AttendanceRecord::query()->create($attributes);

        return response()->json([
            'message' => __('hr.attendance_created'),
            'data' => new AttendanceRecordResource($record->load(self::LIST_RELATIONS)),
        ], 201);
    }

    public function update(UpdateAttendanceRecordRequest $request, AttendanceRecord $attendanceRecord): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureRecordInAllowedBranch($attendanceRecord->branch_id, $allowedBranchId);
        $this->abortIfLockedByPayroll($attendanceRecord);

        $validated = $request->validated();
        // Perusahaan record tidak pernah dipindah lewat payload: selalu perusahaan aktif.
        $this->stampActiveCompany($request, $validated);
        if (array_key_exists('employee_id', $validated)) {
            $this->ensureEmployeeInAllowedBranch((int) $validated['employee_id'], $allowedBranchId);
            $this->abortUnlessEmployeeInTenantScope($request, $validated['employee_id'], withBranch: false);
        }

        $merged = array_merge([
            'employee_id' => $attendanceRecord->employee_id,
            'branch_id' => $attendanceRecord->branch_id,
            'work_shift_id' => $attendanceRecord->work_shift_id,
            'attendance_date' => $attendanceRecord->attendance_date->format('Y-m-d'),
            'clock_in_at' => $attendanceRecord->clock_in_at?->toIso8601String(),
            'clock_out_at' => $attendanceRecord->clock_out_at?->toIso8601String(),
            'status' => $attendanceRecord->status,
        ], $validated);

        $attendanceRecord->update($this->payloadBuilder->build($merged));

        return response()->json([
            'message' => __('hr.attendance_updated'),
            'data' => new AttendanceRecordResource($attendanceRecord->refresh()->load(self::LIST_RELATIONS)),
        ]);
    }

    public function destroy(AttendanceRecord $attendanceRecord): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($attendanceRecord->branch_id, $this->resolveBranchScope(null));
        $this->abortIfLockedByPayroll($attendanceRecord);

        $attendanceRecord->delete();

        return response()->json(['message' => __('hr.attendance_deleted')]);
    }

    /**
     * Entri massal: seluruh baris diproses dalam satu transaksi. Satu baris gagal = semua dibatalkan.
     */
    public function bulkStore(BulkAttendanceRecordRequest $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $createdBy = $request->user()?->id;

        $created = DB::transaction(function () use ($request, $allowedBranchId, $createdBy) {
            $rows = [];

            foreach ($request->validated()['records'] as $row) {
                $this->ensureEmployeeInAllowedBranch((int) $row['employee_id'], $allowedBranchId);
                $this->abortUnlessEmployeeInTenantScope($request, $row['employee_id'], withBranch: false);
                $this->abortUnlessBranchInActiveCompany($request, isset($row['branch_id']) ? (int) $row['branch_id'] : null);
                $row['company_id'] = $this->activeCompanyId($request);

                $existing = AttendanceRecord::query()
                    ->where('employee_id', $row['employee_id'])
                    ->where('attendance_date', $row['attendance_date'])
                    ->first();

                if ($existing !== null) {
                    // Cegah hijack record cabang lain lewat upsert: cek cabang record SEBELUM kunci payroll.
                    $this->ensureRecordInAllowedBranch($existing->branch_id, $allowedBranchId);
                    $this->abortUnlessBranchInActiveCompany($request, $existing->branch_id);
                    $this->abortIfLockedByPayroll($existing);
                }

                $attributes = $this->payloadBuilder->build($row) + ['created_by' => $createdBy];

                $record = AttendanceRecord::query()->updateOrCreate(
                    ['employee_id' => $row['employee_id'], 'attendance_date' => $row['attendance_date']],
                    $attributes,
                );

                $rows[] = $record->id;
            }

            return $rows;
        });

        return response()->json([
            'message' => __('hr.attendance_bulk_saved'),
            'count' => count($created),
            'ids' => $created,
        ], 201);
    }

    /**
     * Rekap bulanan per karyawan: jumlah hadir/terlambat/absen/cuti, total menit terlambat dan kerja.
     */
    public function monthlySummary(MonthlyAttendanceSummaryRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $allowedBranchId = $this->resolveBranchScope(
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        );

        $period = Carbon::create((int) $validated['year'], (int) $validated['month'], 1);

        $rows = DB::table('attendance_records')
            ->join('employees', 'employees.id', '=', 'attendance_records.employee_id')
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'attendance_records.company_id', $this->activeCompanyId($request)))
            ->whereBetween('attendance_date', [$period->copy()->startOfMonth(), $period->copy()->endOfMonth()])
            ->when($allowedBranchId !== null, fn ($q) => $q->where('attendance_records.branch_id', $allowedBranchId))
            ->groupBy('attendance_records.employee_id', 'employees.name')
            ->selectRaw("
                attendance_records.employee_id,
                employees.name as employee_name,
                SUM(CASE WHEN attendance_records.status IN ('present', 'late') THEN 1 ELSE 0 END) as present_days,
                SUM(CASE WHEN attendance_records.status = 'late' THEN 1 ELSE 0 END) as late_days,
                SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) as absent_days,
                SUM(CASE WHEN attendance_records.status = 'leave' THEN 1 ELSE 0 END) as leave_days,
                SUM(attendance_records.late_minutes) as total_late_minutes,
                SUM(attendance_records.work_minutes) as total_work_minutes
            ")
            ->orderBy('employees.name')
            ->get();

        return response()->json([
            'year' => (int) $validated['year'],
            'month' => (int) $validated['month'],
            'data' => $rows->map(fn ($row) => [
                'employee_id' => (int) $row->employee_id,
                'employee_name' => $row->employee_name,
                'present_days' => (int) $row->present_days,
                'late_days' => (int) $row->late_days,
                'absent_days' => (int) $row->absent_days,
                'leave_days' => (int) $row->leave_days,
                'total_late_minutes' => (int) $row->total_late_minutes,
                'total_work_minutes' => (int) $row->total_work_minutes,
            ])->values(),
        ]);
    }

    /**
     * Record perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Karyawan di luar cabang scope dianggap tidak ditemukan (404), konsisten dengan record cabang lain.
     */
    private function ensureEmployeeInAllowedBranch(int $employeeId, ?int $allowedBranchId): void
    {
        if ($allowedBranchId === null) {
            return;
        }

        $employeeBranchId = Employee::query()
            ->whereKey($employeeId)
            ->first()
            ?->currentEmployment?->branch_id;

        $this->ensureRecordInAllowedBranch($employeeBranchId, $allowedBranchId);
    }

    private function abortIfLockedByPayroll(AttendanceRecord $attendanceRecord): void
    {
        if ($attendanceRecord->is_locked_by_payroll) {
            throw ApiErrorException::translated(
                422,
                'hr.attendance_locked_by_payroll',
                'hr.attendance_locked_by_payroll',
            );
        }
    }

    /**
     * Membaca query param sebagai int hanya bila skalar numerik; array/objek diabaikan (tidak 500).
     */
    private function scalarInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function scalarString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isIsoDate(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && Carbon::hasFormat($value, 'Y-m-d');
    }
}
