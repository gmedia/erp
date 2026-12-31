<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\PersonalDataRequest;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use App\Support\Privacy\PersonalDataRequestSettings;
use App\Support\Privacy\PersonalDataSubjectLocator;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Langkah permintaan data pribadi (#2263): diterima, identitas diperiksa, (penghapusan: disetujui), selesai atau ditolak.
 * Setiap langkah mengunci barisnya, memeriksa status terbaru, lalu mencatat pelaku dan waktunya. Pelaksanaan penghapusan
 * ada di {@see ExecutePersonalDataDeletionAction}.
 */
final class PersonalDataRequestWorkflowAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PersonalDataSubjectLocator $subjects,
        private readonly DeletionPreconditions $preconditions,
    ) {}

    public static function typeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'personal_data.type_mismatch', 'personal_data.error.type_mismatch');
    }

    public static function invalidStatus(PersonalDataRequest $request): ApiErrorException
    {
        return ApiErrorException::translated(422, 'personal_data.invalid_status', 'personal_data.error.invalid_status', [
            'status' => __('personal_data.status.' . $request->status),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  payload tervalidasi
     * @param  int|null  $branchId  batas cabang pengguna; null = semua cabang perusahaan
     */
    public function register(array $data, int $companyId, ?int $branchId, User $actor): PersonalDataRequest
    {
        return TransactionRetrier::run(function () use ($data, $companyId, $branchId, $actor): PersonalDataRequest {
            $subjectType = (string) $data['subject_type'];
            $subject = $this->subjects->find($subjectType, (int) $data['subject_id'], $companyId, $branchId);

            if ($subject === null) {
                // Pesan yang sama untuk id yang tidak ada dan id milik perusahaan atau cabang lain.
                throw ValidationException::withMessages(['subject_id' => [__('personal_data.error.subject_not_found')]]);
            }

            if ($data['type'] === PersonalDataRequest::TYPE_DELETION) {
                $this->preconditions->assertNotAnonymised($subjectType, (int) $subject->getKey());
            }

            $receivedAt = isset($data['received_at'])
                ? Carbon::parse((string) $data['received_at'])->setTimezone((string) config('app.timezone'))
                : now();

            return PersonalDataRequest::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId ?? $this->subjects->branchId($subjectType, $subject),
                'request_number' => $this->numbers->execute(
                    documentType: 'personal_data_request',
                    prefix: 'PDR',
                    branchId: null,
                    date: $receivedAt,
                    companyId: $companyId,
                    existingModel: PersonalDataRequest::class,
                    numberColumn: 'request_number',
                ),
                'type' => $data['type'],
                'subject_type' => $subjectType,
                'subject_id' => $subject->getKey(),
                'subject_ulid' => $subject->getAttribute('ulid'),
                'status' => PersonalDataRequest::STATUS_RECEIVED,
                'requester_relation' => $data['requester_relation'],
                'requester_name' => $data['requester_name'],
                'requester_contact' => $data['requester_contact'],
                'description' => $data['description'] ?? null,
                'received_at' => $receivedAt,
                'due_at' => $receivedAt->copy()->addHours(PersonalDataRequestSettings::deadlineHours()),
                'registered_by' => $actor->id,
            ]);
        });
    }

    public function verify(PersonalDataRequest $request, string $note, User $actor): PersonalDataRequest
    {
        return $this->step($request, [PersonalDataRequest::STATUS_RECEIVED], fn (PersonalDataRequest $locked) => $locked->fill([
            'status' => PersonalDataRequest::STATUS_VERIFIED,
            'verification_note' => $note,
            'verified_at' => now(),
            'verified_by' => $actor->id,
        ]));
    }

    public function reject(PersonalDataRequest $request, string $reason, User $actor): PersonalDataRequest
    {
        return $this->step($request, PersonalDataRequest::OPEN_STATUSES, fn (PersonalDataRequest $locked) => $locked->fill([
            'status' => PersonalDataRequest::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'rejected_at' => now(),
            'rejected_by' => $actor->id,
            // Pemberitahuan sebelum ini bukan tentang penolakan, jadi alasannya masih harus disampaikan.
            'notified_at' => null,
            'notified_by' => null,
        ]));
    }

    /**
     * Menutup permintaan akses (berkas sudah diunduh untuk diserahkan) atau perbaikan (dengan catatan perubahannya).
     */
    public function complete(PersonalDataRequest $request, ?string $note, User $actor): PersonalDataRequest
    {
        return $this->step($request, [PersonalDataRequest::STATUS_VERIFIED], function (PersonalDataRequest $locked) use ($note, $actor): void {
            if ($locked->type === PersonalDataRequest::TYPE_DELETION) {
                throw self::typeMismatch();
            }

            if ($locked->type === PersonalDataRequest::TYPE_ACCESS && $locked->exported_at === null) {
                throw ApiErrorException::translated(422, 'personal_data.export_required', 'personal_data.error.export_required');
            }

            if ($locked->type === PersonalDataRequest::TYPE_CORRECTION && blank($note)) {
                throw ValidationException::withMessages(['completion_note' => [__('personal_data.error.completion_note_required')]]);
            }

            $locked->fill([
                'status' => PersonalDataRequest::STATUS_COMPLETED,
                'completion_note' => $note,
                'completed_at' => now(),
                'completed_by' => $actor->id,
            ]);
        });
    }

    /**
     * Persetujuan penghapusan oleh orang kedua. Penahan diperiksa di sini dan sekali lagi saat pelaksanaan.
     */
    public function approve(PersonalDataRequest $request, bool $documentsArchived, User $actor): PersonalDataRequest
    {
        return $this->step($request, [PersonalDataRequest::STATUS_VERIFIED], function (PersonalDataRequest $locked) use ($documentsArchived, $actor): void {
            if ($locked->type !== PersonalDataRequest::TYPE_DELETION) {
                throw self::typeMismatch();
            }

            $this->preconditions->assertSecondPerson($locked, $actor->id);
            $locked->fill([
                'status' => PersonalDataRequest::STATUS_APPROVED,
                'approved_at' => now(),
                'approved_by' => $actor->id,
                'documents_archived' => $documentsArchived,
            ]);
            $this->preconditions->assertExecutable($locked);
        });
    }

    /**
     * Tanggal pemohon diberi tahu; boleh sebelum atau sesudah penghapusan.
     */
    public function recordNotification(PersonalDataRequest $request, string $notifiedAt, User $actor): PersonalDataRequest
    {
        return $this->step($request, PersonalDataRequest::STATUSES, function (PersonalDataRequest $locked) use ($notifiedAt, $actor): void {
            $moment = Carbon::parse($notifiedAt)->setTimezone((string) config('app.timezone'));

            if ($moment->lt($locked->received_at)) {
                throw ValidationException::withMessages(['notified_at' => [__('personal_data.error.notified_before_received')]]);
            }

            $locked->fill(['notified_at' => $moment, 'notified_by' => $actor->id]);
        });
    }

    /**
     * @param  list<string>  $from  status yang boleh menjalankan langkah ini
     * @param  Closure(PersonalDataRequest): mixed  $change
     */
    private function step(PersonalDataRequest $request, array $from, Closure $change): PersonalDataRequest
    {
        return TransactionRetrier::run(function () use ($request, $from, $change): PersonalDataRequest {
            $locked = PersonalDataRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $from, true)) {
                throw self::invalidStatus($locked);
            }

            $change($locked);
            $locked->forgetRequesterWhenDone();
            $locked->save();

            return $locked;
        });
    }
}
