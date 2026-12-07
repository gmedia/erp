<?php

namespace App\Actions\Hr;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Membuat pengajuan cuti draft. Dipakai bersama oleh controller HR dan ESS (T3A-PR3a, #1046).
 *
 * - `total_days` dihitung BCMath: setengah hari = '0.50' (wajib satu tanggal),
 *   selain itu inklusif hari kalender start..end.
 * - Lintas tahun kalender ditolak (422) agar saldo tahunan tetap konsisten.
 * - Lampiran (`attachment_upload_id`) divalidasi token lalu dipromosikan di dalam transaksi.
 */
class CreateLeaveRequestAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PromoteChunkedUploadAction $promote,
    ) {}

    /**
     * Menghitung total hari cuti tanpa float. Tanggal sudah tervalidasi format Y-m-d.
     *
     * @throws ApiErrorException 422 bila setengah hari lintas tanggal, rentang terbalik, atau lintas tahun
     */
    public static function calculateTotalDays(string $startDate, string $endDate, bool $isHalfDay): string
    {
        if ($isHalfDay) {
            if ($startDate !== $endDate) {
                throw ApiErrorException::translated(422, 'hr.leave_half_day_single_date', 'hr.leave_half_day_single_date');
            }

            return '0.50';
        }

        $start = Carbon::createFromFormat('!Y-m-d', $startDate, 'UTC');
        $end = Carbon::createFromFormat('!Y-m-d', $endDate, 'UTC');

        if ($end->lt($start)) {
            throw ApiErrorException::translated(422, 'hr.leave_invalid_date_range', 'hr.leave_invalid_date_range');
        }

        if ($start->year !== $end->year) {
            throw ApiErrorException::translated(422, 'hr.leave_cross_year_not_allowed', 'hr.leave_cross_year_not_allowed');
        }

        // Selisih kalender UTC murni (tanpa DST/zona lokal); diff()->days selalu integer non-negatif di sini.
        $days = (int) $start->diff($end)->days + 1;

        return bcadd((string) $days, '0', 2);
    }

    /**
     * @param  array<string, mixed>  $data  start_date, end_date, leave_type_id, is_half_day, reason, attachment_upload_id?
     */
    public function execute(Employee $employee, array $data, ?int $createdBy): LeaveRequest
    {
        $employment = $employee->currentEmployment;
        $branchId = (int) $employment?->branch_id;
        $companyId = $employment?->company_id;

        if ($branchId === 0) {
            throw ApiErrorException::translated(422, 'hr.leave_employee_branch_missing', 'hr.leave_employee_branch_missing');
        }

        $isHalfDay = (bool) ($data['is_half_day'] ?? false);
        $startDate = (string) $data['start_date'];
        $endDate = (string) ($data['end_date'] ?? $startDate);

        $totalDays = self::calculateTotalDays($startDate, $endDate, $isHalfDay);

        return DB::transaction(function () use ($employee, $data, $branchId, $companyId, $startDate, $endDate, $totalDays, $isHalfDay, $createdBy): LeaveRequest {
            $attachmentPath = null;

            if (! empty($data['attachment_upload_id'])) {
                $attachmentPath = $this->promote->execute((string) $data['attachment_upload_id'], 'leave_attachment');
            }

            $number = $this->numbers->execute(
                documentType: LeaveRequest::DOCUMENT_TYPE,
                prefix: LeaveRequest::DOCUMENT_PREFIX,
                branchId: $branchId,
                date: Carbon::parse($startDate),
                companyId: $companyId,
                existingModel: LeaveRequest::class,
                numberColumn: 'request_number',
            );

            return LeaveRequest::query()->create([
                'request_number' => $number,
                'employee_id' => $employee->id,
                'branch_id' => $branchId,
                'company_id' => $companyId,
                'leave_type_id' => (int) $data['leave_type_id'],
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_days' => $totalDays,
                'is_half_day' => $isHalfDay,
                'reason' => (string) $data['reason'],
                'attachment_path' => $attachmentPath,
                'status' => LeaveRequest::STATUS_DRAFT,
                'is_locked_by_payroll' => false,
                'created_by' => $createdBy,
            ]);
        });
    }
}
