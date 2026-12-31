<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\Exceptions\ApiErrorException;
use App\Models\PersonalDataRequest;
use App\Support\Privacy\PersonalDataInventory;
use App\Support\Privacy\PersonalDataRows;
use App\Support\Privacy\PersonalDataSubjectLocator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Syarat penghapusan data pribadi (#2263). Dipakai pratinjau, persetujuan, dan sekali lagi setelah penguncian saat
 * pelaksanaan, supaya ketiganya tidak bisa berbeda.
 */
final class DeletionPreconditions
{
    public function __construct(
        private readonly PersonalDataRows $rows,
        private readonly PersonalDataInventory $inventory,
        private readonly PersonalDataSubjectLocator $subjects,
    ) {}

    public static function subjectUnavailable(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'personal_data.subject_unavailable', 'personal_data.error.subject_unavailable');
    }

    /**
     * @param  array{code: string, count: int}  $hold
     */
    public static function holdLabel(array $hold): string
    {
        return __('personal_data.hold.' . $hold['code'], ['count' => (string) $hold['count']]);
    }

    /**
     * Penahan subjek, ditambah permintaan lain orang yang sama yang belum dijawab: setelah penghapusan, permintaan itu
     * tidak bisa dijawab lagi dan kontak pemohonnya ikut hilang.
     *
     * @return list<array{code: string, count: int}>
     */
    public function holds(PersonalDataRequest $request): array
    {
        $holds = $this->rows->holds($request->subject_type, $request->subject_id);
        $unanswered = PersonalDataRequest::query()
            ->where('subject_type', $request->subject_type)
            ->where('subject_id', $request->subject_id)
            ->whereKeyNot($request->id)
            ->where(fn (Builder $other) => $other
                ->whereIn('status', PersonalDataRequest::OPEN_STATUSES)
                ->orWhere(fn (Builder $rejected) => $rejected
                    ->where('status', PersonalDataRequest::STATUS_REJECTED)
                    ->whereNull('notified_at')))
            ->count();

        return $unanswered === 0 ? $holds : [...$holds, ['code' => 'other_requests', 'count' => $unanswered]];
    }

    public function assertExecutable(PersonalDataRequest $request): void
    {
        $this->assertNotAnonymised($request->subject_type, $request->subject_id);

        if ($this->subjects->find($request->subject_type, $request->subject_id, $request->company_id) === null) {
            throw self::subjectUnavailable();
        }

        $holds = $this->holds($request);

        if ($holds !== []) {
            throw ApiErrorException::translated(422, 'personal_data.subject_active', 'personal_data.error.subject_active', [
                'reasons' => implode(', ', array_map(self::holdLabel(...), $holds)),
            ]);
        }

        if (! $request->documents_archived
            && $this->inventory->summary($request->subject_type, $request->subject_id, $request->company_id)['documents_to_archive'] > 0) {
            throw ApiErrorException::translated(422, 'personal_data.archive_required', 'personal_data.error.archive_required');
        }
    }

    /**
     * Penyetuju tidak boleh orang yang mencatat permintaan atau memeriksa identitas.
     */
    public function assertSecondPerson(PersonalDataRequest $request, ?int $approverId): void
    {
        if ($approverId === null || in_array($approverId, [$request->registered_by, $request->verified_by], true)) {
            throw ApiErrorException::translated(422, 'personal_data.second_person_required', 'personal_data.error.second_person_required');
        }
    }

    public function assertNotAnonymised(string $subjectType, int $subjectId): void
    {
        $done = PersonalDataRequest::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('type', PersonalDataRequest::TYPE_DELETION)
            ->where('status', PersonalDataRequest::STATUS_COMPLETED)
            ->exists();

        if ($done) {
            throw ApiErrorException::translated(422, 'personal_data.already_anonymised', 'personal_data.error.already_anonymised');
        }
    }
}
