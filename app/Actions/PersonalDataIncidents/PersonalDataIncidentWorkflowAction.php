<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataIncidents;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\PersonalDataIncident;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use App\Support\Privacy\PersonalDataRequestSettings;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Alur kerja register insiden data pribadi (#2282):
 * detected -> assessing -> notified -> (request-close -> approve-close oleh orang kedua) -> closed.
 */
final class PersonalDataIncidentWorkflowAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public static function invalidStatus(PersonalDataIncident $incident): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'personal_data_incident.invalid_status',
            'personal_data_incident.error.invalid_status',
            ['status' => __('personal_data_incident.status.' . $incident->status)],
        );
    }

    public static function closeRequestRequired(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'personal_data_incident.close_request_required',
            'personal_data_incident.error.close_request_required',
        );
    }

    public static function secondPersonRequired(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'personal_data_incident.second_person_required',
            'personal_data_incident.error.second_person_required',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function register(array $data, int $companyId, User $actor): PersonalDataIncident
    {
        return TransactionRetrier::run(function () use ($data, $companyId, $actor): PersonalDataIncident {
            $detectedAt = isset($data['detected_at'])
                ? Carbon::parse((string) $data['detected_at'])->setTimezone((string) config('app.timezone'))
                : now();

            return PersonalDataIncident::query()->create([
                'company_id' => $companyId,
                'branch_id' => $data['branch_id'] ?? null,
                'incident_number' => $this->numbers->execute(
                    documentType: 'personal_data_incident',
                    prefix: 'PDI',
                    branchId: null,
                    date: $detectedAt,
                    companyId: $companyId,
                    existingModel: PersonalDataIncident::class,
                    numberColumn: 'incident_number',
                ),
                'title' => $data['title'],
                'severity' => $data['severity'],
                'status' => PersonalDataIncident::STATUS_DETECTED,
                'detected_at' => $detectedAt,
                'deadline_at' => $detectedAt->copy()->addHours(PersonalDataRequestSettings::deadlineHours()),
                'affected_data_categories' => array_values($data['affected_data_categories']),
                'estimated_affected_count' => $data['estimated_affected_count'] ?? null,
                'summary' => $data['summary'],
                'containment_actions' => $data['containment_actions'] ?? null,
                'reported_by_user_id' => $actor->id,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PersonalDataIncident $incident, array $data): PersonalDataIncident
    {
        return $this->step($incident, PersonalDataIncident::OPEN_STATUSES, function (PersonalDataIncident $locked) use ($data): void {
            if ($locked->isClosePending()) {
                throw self::invalidStatus($locked);
            }

            if (array_key_exists('affected_data_categories', $data)) {
                $data['affected_data_categories'] = array_values((array) $data['affected_data_categories']);
            }

            $locked->fill($data);
        });
    }

    public function delete(PersonalDataIncident $incident): void
    {
        TransactionRetrier::run(function () use ($incident): void {
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PersonalDataIncident::STATUS_DETECTED) {
                throw self::invalidStatus($locked);
            }

            $locked->delete();
        });
    }

    public function assess(PersonalDataIncident $incident, ?string $containmentActions): PersonalDataIncident
    {
        return $this->step($incident, [PersonalDataIncident::STATUS_DETECTED], function (PersonalDataIncident $locked) use ($containmentActions): void {
            $locked->status = PersonalDataIncident::STATUS_ASSESSING;

            if ($containmentActions !== null) {
                $locked->containment_actions = $containmentActions;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function notify(PersonalDataIncident $incident, array $data): PersonalDataIncident
    {
        return $this->step(
            $incident,
            [PersonalDataIncident::STATUS_ASSESSING, PersonalDataIncident::STATUS_NOTIFIED],
            function (PersonalDataIncident $locked) use ($data): void {
                if ($locked->isClosePending()) {
                    throw self::invalidStatus($locked);
                }

                $authorityAt = $this->parseMoment($data['authority_notified_at'] ?? null, 'authority_notified_at', $locked->detected_at);
                $subjectsAt = $this->parseMoment($data['subjects_notified_at'] ?? null, 'subjects_notified_at', $locked->detected_at);

                $finalAuthorityAt = $authorityAt ?? $locked->authority_notified_at;
                $finalSubjectsAt = $subjectsAt ?? $locked->subjects_notified_at;

                if ($finalAuthorityAt === null && $finalSubjectsAt === null) {
                    throw ValidationException::withMessages([
                        'authority_notified_at' => [__('personal_data_incident.error.notification_timestamp_required')],
                    ]);
                }

                $locked->status = PersonalDataIncident::STATUS_NOTIFIED;
                $locked->authority_notified_at = $finalAuthorityAt;
                $locked->subjects_notified_at = $finalSubjectsAt;

                if (array_key_exists('notification_reference', $data)) {
                    $locked->notification_reference = $data['notification_reference'];
                }

                if (array_key_exists('containment_actions', $data) && $data['containment_actions'] !== null) {
                    $locked->containment_actions = $data['containment_actions'];
                }
            },
        );
    }

    public function requestClose(PersonalDataIncident $incident, string $closureNotes, User $actor): PersonalDataIncident
    {
        return $this->step($incident, [PersonalDataIncident::STATUS_NOTIFIED], function (PersonalDataIncident $locked) use ($closureNotes, $actor): void {
            if ($locked->isClosePending()) {
                throw self::invalidStatus($locked);
            }

            $locked->closed_by_user_id = $actor->id;
            $locked->closure_notes = $closureNotes;
        });
    }

    public function approveClose(PersonalDataIncident $incident, User $actor): PersonalDataIncident
    {
        return $this->step($incident, [PersonalDataIncident::STATUS_NOTIFIED], function (PersonalDataIncident $locked) use ($actor): void {
            if ($locked->closed_by_user_id === null) {
                throw self::closeRequestRequired();
            }

            if ($locked->closed_by_user_id === $actor->id) {
                throw self::secondPersonRequired();
            }

            $locked->close_approved_by_user_id = $actor->id;
            $locked->closed_at = now();
            $locked->status = PersonalDataIncident::STATUS_CLOSED;
        });
    }

    private function parseMoment(mixed $value, string $field, Carbon $detectedAt): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $moment = Carbon::parse((string) $value)->setTimezone((string) config('app.timezone'));

        if ($moment->lt($detectedAt)) {
            throw ValidationException::withMessages([
                $field => [__('personal_data_incident.error.notified_before_detected')],
            ]);
        }

        return $moment;
    }

    /**
     * @param  list<string>  $from
     * @param  Closure(PersonalDataIncident): mixed  $change
     */
    private function step(PersonalDataIncident $incident, array $from, Closure $change): PersonalDataIncident
    {
        return TransactionRetrier::run(function () use ($incident, $from, $change): PersonalDataIncident {
            $locked = PersonalDataIncident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $from, true)) {
                throw self::invalidStatus($locked);
            }

            $change($locked);
            $locked->save();

            return $locked;
        });
    }
}
