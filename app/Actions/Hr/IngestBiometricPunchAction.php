<?php

namespace App\Actions\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use App\Models\Employment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Memproses satu punch dari perangkat biometrik (T6D-PR7, #1397).
 *
 * - Perangkat diautentikasi lewat token bearer (hash SHA-256, dibandingkan `hash_equals`).
 * - Idempotensi: `dedupe_hash = sha256(device_id|employee_code|punched_at|direction)` dengan unique
 *   `(biometric_device_id, dedupe_hash)`. Punch duplikat mengembalikan log yang ada tanpa AttendanceRecord baru.
 * - Karyawan dicari berdasarkan `employees.employee_id` (kode karyawan) dan HARUS punya penempatan aktif di
 *   perusahaan perangkat. Karyawan tidak dikenal atau milik perusahaan lain menghasilkan respons 422 yang sama
 *   (tanpa oracle keberadaan).
 * - Tidak pernah menyimpan atau menerima template biometrik; hanya identifier, waktu, arah, dan payload audit.
 */
class IngestBiometricPunchAction
{
    public function __construct(private readonly AttendanceRecordPayload $payloadBuilder) {}

    /**
     * Kunci dedupe deterministik. Dipakai juga oleh test untuk memastikan idempotensi.
     */
    public static function dedupeHash(int $deviceId, string $employeeCode, Carbon $punchedAt, string $direction): string
    {
        return hash('sha256', implode('|', [
            $deviceId,
            $employeeCode,
            $punchedAt->copy()->utc()->format('Y-m-d H:i:s'),
            $direction,
        ]));
    }

    /**
     * @param  array{employee_code: string, punched_at: string, direction?: string|null}  $punch
     * @param  array<string, mixed>  $rawPayload
     * @return array{log: BiometricAttendanceLog, created: bool}
     *
     * @throws ApiErrorException 422 seragam bila karyawan tidak dikenal di perusahaan perangkat (log tetap tersimpan)
     */
    public function execute(BiometricDevice $device, array $punch, array $rawPayload = []): array
    {
        $punchedAt = Carbon::parse($punch['punched_at'])->utc();
        $employeeCode = trim($punch['employee_code']);
        $direction = $this->normalizeDirection($punch['direction'] ?? null);
        $dedupeHash = self::dedupeHash($device->id, $employeeCode, $punchedAt, $direction);

        $result = DB::transaction(function () use ($device, $employeeCode, $punchedAt, $direction, $dedupeHash, $rawPayload): array {
            // Kunci perangkat agar dua punch identik yang tiba bersamaan tidak sama-sama lolos cek duplikat.
            BiometricDevice::query()->whereKey($device->id)->lockForUpdate()->first();

            $existing = BiometricAttendanceLog::query()
                ->where('biometric_device_id', $device->id)
                ->where('dedupe_hash', $dedupeHash)
                ->first();

            if ($existing !== null) {
                return ['log' => $existing, 'created' => false];
            }

            $employment = $this->resolveCurrentEmployment($device->company_id, $employeeCode);

            $log = BiometricAttendanceLog::query()->create([
                'company_id' => $device->company_id,
                'biometric_device_id' => $device->id,
                'employee_id' => $employment?->employee_id,
                'employee_code' => $employeeCode,
                'punched_at' => $punchedAt,
                'direction' => $direction,
                'dedupe_hash' => $dedupeHash,
                'raw_payload' => $rawPayload === [] ? null : $rawPayload,
            ]);

            if ($employment === null) {
                $log->forceFill(['error_code' => BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND])->save();

                return ['log' => $log, 'created' => true];
            }

            // `attendance_records.branch_id` wajib (NOT NULL). Karyawan tanpa cabang tidak bisa dicatat absensinya;
            // dijawab 422 terpisah (bukan 500) dan penyebabnya berbeda dari kode karyawan tidak dikenal.
            if ($employment->branch_id === null) {
                $log->forceFill(['error_code' => BiometricAttendanceLog::ERROR_EMPLOYEE_NO_BRANCH])->save();

                return ['log' => $log, 'created' => true];
            }

            $record = $this->applyToAttendance($employment, $punchedAt, $direction);

            $log->forceFill([
                'attendance_record_id' => $record->id,
                'processed_at' => Carbon::now(),
            ])->save();

            $device->forceFill(['last_seen_at' => Carbon::now()])->save();

            return ['log' => $log, 'created' => true];
        });

        // 422 diberikan SETELAH commit agar log jejak audit tidak ikut rollback. Berlaku juga untuk duplikat
        // punch yang karyawannya tetap tidak dikenal, sehingga respons tidak berbeda antara baru dan ulang.
        $errorCode = $result['log']->error_code;

        if ($errorCode === BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND) {
            throw ApiErrorException::translated(422, 'biometric.employee_not_found', 'biometric.employee_not_found');
        }

        if ($errorCode === BiometricAttendanceLog::ERROR_EMPLOYEE_NO_BRANCH) {
            throw ApiErrorException::translated(422, 'biometric.employee_no_branch', 'biometric.employee_no_branch');
        }

        return $result;
    }

    private function normalizeDirection(?string $direction): string
    {
        return match (strtolower((string) $direction)) {
            'in', 'check_in', 'checkin', '0' => BiometricAttendanceLog::DIRECTION_IN,
            'out', 'check_out', 'checkout', '1' => BiometricAttendanceLog::DIRECTION_OUT,
            default => BiometricAttendanceLog::DIRECTION_UNKNOWN,
        };
    }

    /**
     * Karyawan dengan kode `employee_id` ini dan penempatan aktif di perusahaan tersebut.
     * Karyawan milik perusahaan lain tidak ditemukan di sini (anti-IDOR).
     */
    private function resolveCurrentEmployment(int $companyId, string $employeeCode): ?Employment
    {
        return Employment::query()
            ->where('company_id', $companyId)
            ->where('is_current', true)
            ->whereHas('employee', fn ($query) => $query->where('employee_id', $employeeCode))
            ->with('employee:id,employee_id')
            ->orderBy('id')
            ->first();
    }

    /**
     * Upsert satu baris absensi harian per karyawan (selaras `AttendanceRecordController::bulkStore`).
     * Punch masuk mengisi `clock_in_at` (paling awal), punch keluar mengisi `clock_out_at` (paling akhir).
     */
    private function applyToAttendance(Employment $employment, Carbon $punchedAt, string $direction): AttendanceRecord
    {
        $attendanceDate = $punchedAt->copy()->setTimezone(config('app.timezone'))->toDateString();

        $existing = AttendanceRecord::query()
            ->where('employee_id', $employment->employee_id)
            ->where('attendance_date', $attendanceDate)
            ->first();

        if ($existing !== null && $existing->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'biometric.attendance_locked_by_payroll', 'biometric.attendance_locked_by_payroll');
        }

        $clockIn = $existing?->clock_in_at;
        $clockOut = $existing?->clock_out_at;

        if ($direction === BiometricAttendanceLog::DIRECTION_OUT) {
            $clockOut = $clockOut === null || $punchedAt->gt($clockOut) ? $punchedAt : $clockOut;
        } else {
            $clockIn = $clockIn === null || $punchedAt->lt($clockIn) ? $punchedAt : $clockIn;
        }

        $attributes = $this->payloadBuilder->build([
            'employee_id' => $employment->employee_id,
            'attendance_date' => $attendanceDate,
            'branch_id' => $employment->branch_id,
            'company_id' => $employment->company_id,
            'clock_in_at' => $clockIn,
            'clock_out_at' => $clockOut,
            'source' => AttendanceRecord::SOURCE_IMPORT,
        ]);

        return AttendanceRecord::query()->updateOrCreate(
            ['employee_id' => $employment->employee_id, 'attendance_date' => $attendanceDate],
            $attributes,
        );
    }
}
