<?php

namespace App\Http\Controllers\Hr;

use App\Actions\Hr\AttendanceRecordPayload;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Hr\AttendanceRecordResource;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Self-service absensi. Karyawan HANYA bisa membaca/menulis absensinya sendiri:
 * `employee` selalu diresolusi dari user login di server, bukan dari input klien.
 */
class EssAttendanceController extends Controller
{
    public function __construct(private readonly AttendanceRecordPayload $payloadBuilder) {}

    public function index(Request $request): JsonResponse
    {
        // Riwayat hanya butuh karyawan terhubung (bukan penempatan cabang); 404 selaras endpoint ESS lain.
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        $perPage = is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15;

        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';
        $month = $request->query('month');
        $monthRange = is_string($month) && preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1
            ? Carbon::createFromFormat('!Y-m', $month)
            : null;

        $records = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->when($monthRange !== null, fn ($query) => $query->whereBetween('attendance_date', [
                $monthRange->copy()->startOfMonth()->toDateString(),
                $monthRange->copy()->endOfMonth()->toDateString(),
            ]))
            ->when($search !== '', fn ($query) => $query->where(
                fn ($inner) => $inner->where('status', 'like', "%{$search}%")->orWhere('notes', 'like', "%{$search}%"),
            ))
            ->orderByDesc('attendance_date')
            ->paginate(min(max($perPage, 1), 100));

        return AttendanceRecordResource::collection($records)->response();
    }

    public function clockIn(Request $request): JsonResponse
    {
        $employee = $this->resolveLinkedEmployee($request);
        $data = $this->validatedClock($request);

        $today = Carbon::today();

        $existing = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $today)
            ->first();

        if ($existing !== null && $existing->clock_in_at !== null) {
            throw ApiErrorException::translated(422, 'hr.attendance_already_clocked_in', 'hr.attendance_already_clocked_in');
        }

        // Cek kunci payroll SEBELUM mutasi (jangan menimpa record yang sudah dikunci).
        if ($existing !== null && $existing->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'hr.attendance_locked_by_payroll', 'hr.attendance_locked_by_payroll');
        }

        $employment = $employee->currentEmployment;
        $now = Carbon::now();

        $attributes = $this->payloadBuilder->build([
            'attendance_date' => $today->format('Y-m-d'),
            'work_shift_id' => $data['work_shift_id'] ?? null,
            'clock_in_at' => $now,
            'source' => $data['source'],
        ]);

        $attributes += [
            'employee_id' => $employee->id,
            'branch_id' => $employment->branch_id,
            'company_id' => $employment->company_id,
            'attendance_date' => $today->format('Y-m-d'),
            'source' => $data['source'],
            'created_by' => $request->user()?->id,
        ];

        $record = $existing ?? new AttendanceRecord;
        $record->fill($attributes)->save();

        return response()->json([
            'message' => __('hr.attendance_clocked_in'),
            'data' => new AttendanceRecordResource($record->refresh()->load('employee')),
        ], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $employee = $this->resolveLinkedEmployee($request);
        $this->validatedClock($request);

        $today = Carbon::today();

        // Shift malam (mis. 23:00 → 07:00) masuk kemarin: bila hari ini belum clock-in, tutup record kemarin.
        $record = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $today)
            ->whereNotNull('clock_in_at')
            ->first();

        if ($record === null) {
            $record = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $today->copy()->subDay())
                ->whereNotNull('clock_in_at')
                ->where(fn ($q) => $q->whereNull('clock_out_at')->orWhereDate('clock_out_at', $today))
                ->first();
        }

        if ($record === null) {
            throw ApiErrorException::translated(422, 'hr.attendance_not_clocked_in', 'hr.attendance_not_clocked_in');
        }

        if ($record->clock_out_at !== null) {
            throw ApiErrorException::translated(422, 'hr.attendance_already_clocked_out', 'hr.attendance_already_clocked_out');
        }

        if ($record->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'hr.attendance_locked_by_payroll', 'hr.attendance_locked_by_payroll');
        }

        $now = Carbon::now();

        $attributes = $this->payloadBuilder->build([
            'employee_id' => $record->employee_id,
            'branch_id' => $record->branch_id,
            'attendance_date' => $record->attendance_date->format('Y-m-d'),
            'work_shift_id' => $record->work_shift_id,
            'clock_in_at' => $record->clock_in_at->toIso8601String(),
            'clock_out_at' => $now->toIso8601String(),
            'status' => $record->status,
        ]);

        $record->update($attributes);

        return response()->json([
            'message' => __('hr.attendance_clocked_out'),
            'data' => new AttendanceRecordResource($record->refresh()->load('employee')),
        ]);
    }

    /**
     * Mengambil karyawan yang terhubung ke user login beserta penempatan cabang aktif.
     *
     * @throws ApiErrorException 422 bila belum terhubung atau tidak punya employment aktif ber-cabang
     */
    private function resolveLinkedEmployee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if ($employee === null || $employee->currentEmployment?->branch_id === null) {
            throw ApiErrorException::translated(422, 'hr.ess_employee_not_linked', 'hr.ess_employee_not_linked');
        }

        return $employee;
    }

    /**
     * @return array{work_shift_id: int|null, source: string}
     */
    private function validatedClock(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'work_shift_id' => ['nullable', 'integer', 'exists:work_shifts,id'],
            'source' => ['nullable', 'in:web,mobile'],
        ]);

        $validated = $validator->validate();

        return [
            'work_shift_id' => isset($validated['work_shift_id']) ? (int) $validated['work_shift_id'] : null,
            'source' => $validated['source'] ?? 'web',
        ];
    }
}
