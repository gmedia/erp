<?php

namespace App\Actions\AssetMaintenances;

use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\AssetMaintenanceSchedule;
use App\Notifiables\AssetMaintenanceScheduledEvent;
use App\Services\NotificationService;
use App\Support\Company\CompanyQueryScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class GenerateScheduledAssetMaintenancesAction
{
    public const REASON_INACTIVE = 'inactive';

    public const REASON_NOT_DUE = 'not_due';

    public const REASON_ALREADY_GENERATED = 'already_generated';

    public const REASON_ASSET_UNAVAILABLE = 'asset_unavailable';

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Generate AssetMaintenance rows for all active schedules due on or before `$asOfDate`.
     *
     * @return array{
     *     date: string,
     *     dry_run: bool,
     *     processed: int,
     *     generated: int,
     *     skipped: int,
     *     items: list<array{schedule_id: int, schedule_ulid: string, title: string, due_date: string, next_due_date: string|null, outcome: string, maintenance_id: int|null}>
     * }
     */
    public function execute(?CarbonImmutable $asOfDate = null, ?int $companyId = null, bool $dryRun = false): array
    {
        $referenceDate = ($asOfDate ?? CarbonImmutable::today())->startOfDay();
        $dateString = $referenceDate->toDateString();

        $query = AssetMaintenanceSchedule::query()
            ->where('is_active', true)
            ->whereDate('next_due_date', '<=', $dateString)
            ->orderBy('next_due_date')
            ->orderBy('id');

        CompanyQueryScope::apply($query, $companyId);

        $schedules = $query->get();

        $generated = 0;
        $skipped = 0;
        $items = [];

        foreach ($schedules as $schedule) {
            $result = $this->generateForSchedule($schedule, $referenceDate, $dryRun);

            if ($result['outcome'] === 'generated' || $result['outcome'] === 'would_generate') {
                $generated++;
            } else {
                $skipped++;
            }

            $items[] = [
                'schedule_id' => $schedule->id,
                'schedule_ulid' => $schedule->ulid,
                'title' => $schedule->title,
                'due_date' => $result['due_date'],
                'next_due_date' => $result['next_due_date'],
                'outcome' => $result['outcome'],
                'maintenance_id' => $result['maintenance']?->id,
            ];
        }

        return [
            'date' => $dateString,
            'dry_run' => $dryRun,
            'processed' => $schedules->count(),
            'generated' => $generated,
            'skipped' => $skipped,
            'items' => $items,
        ];
    }

    /**
     * Atomically generate a single AssetMaintenance record for a schedule if it is due.
     *
     * @return array{
     *     outcome: string,
     *     due_date: string,
     *     next_due_date: string|null,
     *     maintenance: AssetMaintenance|null,
     *     schedule: AssetMaintenanceSchedule
     * }
     */
    public function generateForSchedule(
        AssetMaintenanceSchedule $schedule,
        ?CarbonImmutable $asOfDate = null,
        bool $dryRun = false,
    ): array {
        $referenceDate = ($asOfDate ?? CarbonImmutable::today())->startOfDay();

        if ($dryRun) {
            return $this->previewOne($schedule, $referenceDate);
        }

        $result = DB::transaction(function () use ($schedule, $referenceDate): array {
            $locked = AssetMaintenanceSchedule::query()
                ->whereKey($schedule->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return [
                    'outcome' => self::REASON_ASSET_UNAVAILABLE,
                    'due_date' => $schedule->next_due_date->toDateString(),
                    'next_due_date' => null,
                    'maintenance' => null,
                    'schedule' => $schedule,
                ];
            }

            $dueDate = CarbonImmutable::parse($locked->next_due_date->toDateString());
            $dueDateString = $dueDate->toDateString();

            if (! $locked->is_active) {
                return [
                    'outcome' => self::REASON_INACTIVE,
                    'due_date' => $dueDateString,
                    'next_due_date' => $dueDateString,
                    'maintenance' => null,
                    'schedule' => $locked,
                ];
            }

            if ($locked->last_generated_for_date !== null && $locked->last_generated_for_date->toDateString() === $dueDateString) {
                return [
                    'outcome' => self::REASON_ALREADY_GENERATED,
                    'due_date' => $dueDateString,
                    'next_due_date' => $dueDateString,
                    'maintenance' => null,
                    'schedule' => $locked,
                ];
            }

            if ($dueDate->greaterThan($referenceDate)) {
                return [
                    'outcome' => self::REASON_NOT_DUE,
                    'due_date' => $dueDateString,
                    'next_due_date' => $dueDateString,
                    'maintenance' => null,
                    'schedule' => $locked,
                ];
            }

            $asset = Asset::query()->whereKey($locked->asset_id)->first();

            if ($asset === null) {
                return [
                    'outcome' => self::REASON_ASSET_UNAVAILABLE,
                    'due_date' => $dueDateString,
                    'next_due_date' => $dueDateString,
                    'maintenance' => null,
                    'schedule' => $locked,
                ];
            }

            $notes = $locked->notes !== null && trim($locked->notes) !== ''
                ? $locked->title . "\n\n" . trim($locked->notes)
                : $locked->title;

            $maintenance = AssetMaintenance::query()->create([
                'asset_id' => $locked->asset_id,
                'maintenance_type' => $locked->maintenance_type,
                'status' => 'scheduled',
                'scheduled_at' => $dueDate->startOfDay(),
                'supplier_id' => null,
                'cost' => $locked->estimated_cost ?? 0,
                'notes' => $notes,
                'created_by' => $locked->created_by_user_id,
            ]);

            $nextDueDate = $this->advancePastDate($locked, $dueDate, $referenceDate);

            $locked->update([
                'last_generated_for_date' => $dueDateString,
                'next_due_date' => $nextDueDate->toDateString(),
            ]);

            return [
                'outcome' => 'generated',
                'due_date' => $dueDateString,
                'next_due_date' => $nextDueDate->toDateString(),
                'maintenance' => $maintenance,
                'schedule' => $locked->fresh() ?? $locked,
            ];
        });

        if ($result['outcome'] === 'generated') {
            $this->notifyAssignee($result['schedule'], $result['due_date']);
        }

        return $result;
    }

    /**
     * @return array{
     *     outcome: string,
     *     due_date: string,
     *     next_due_date: string|null,
     *     maintenance: AssetMaintenance|null,
     *     schedule: AssetMaintenanceSchedule
     * }
     */
    private function previewOne(AssetMaintenanceSchedule $schedule, CarbonImmutable $referenceDate): array
    {
        $dueDate = CarbonImmutable::parse($schedule->next_due_date->toDateString());
        $dueDateString = $dueDate->toDateString();

        if (! $schedule->is_active) {
            return [
                'outcome' => self::REASON_INACTIVE,
                'due_date' => $dueDateString,
                'next_due_date' => $dueDateString,
                'maintenance' => null,
                'schedule' => $schedule,
            ];
        }

        if ($schedule->last_generated_for_date !== null && $schedule->last_generated_for_date->toDateString() === $dueDateString) {
            return [
                'outcome' => self::REASON_ALREADY_GENERATED,
                'due_date' => $dueDateString,
                'next_due_date' => $dueDateString,
                'maintenance' => null,
                'schedule' => $schedule,
            ];
        }

        if ($dueDate->greaterThan($referenceDate)) {
            return [
                'outcome' => self::REASON_NOT_DUE,
                'due_date' => $dueDateString,
                'next_due_date' => $dueDateString,
                'maintenance' => null,
                'schedule' => $schedule,
            ];
        }

        if (! Asset::query()->whereKey($schedule->asset_id)->exists()) {
            return [
                'outcome' => self::REASON_ASSET_UNAVAILABLE,
                'due_date' => $dueDateString,
                'next_due_date' => $dueDateString,
                'maintenance' => null,
                'schedule' => $schedule,
            ];
        }

        $nextDueDate = $this->advancePastDate($schedule, $dueDate, $referenceDate);

        return [
            'outcome' => 'would_generate',
            'due_date' => $dueDateString,
            'next_due_date' => $nextDueDate->toDateString(),
            'maintenance' => null,
            'schedule' => $schedule,
        ];
    }

    private function advancePastDate(
        AssetMaintenanceSchedule $schedule,
        CarbonImmutable $dueDate,
        CarbonImmutable $referenceDate,
    ): CarbonImmutable {
        $nextDue = $dueDate;

        do {
            $nextDue = $schedule->computeNextDueDate($nextDue);
        } while ($nextDue->lessThanOrEqualTo($referenceDate));

        return $nextDue;
    }

    private function notifyAssignee(AssetMaintenanceSchedule $schedule, string $forDate): void
    {
        try {
            $schedule->loadMissing(['assignedToEmployee.user', 'asset']);
            $recipient = $schedule->assignedToEmployee?->user;

            if ($recipient === null) {
                return;
            }

            $assetLabel = $schedule->asset !== null
                ? trim($schedule->asset->asset_code . ' ' . $schedule->asset->name)
                : '#' . $schedule->asset_id;

            $this->notifications->send(new AssetMaintenanceScheduledEvent(
                $schedule,
                $forDate,
                new Collection([$recipient]),
                [
                    'title' => __('asset_maintenance_schedule.notification.title', ['title' => $schedule->title]),
                    'body' => __('asset_maintenance_schedule.notification.body', [
                        'title' => $schedule->title,
                        'asset' => $assetLabel,
                        'date' => $forDate,
                    ]),
                ],
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
