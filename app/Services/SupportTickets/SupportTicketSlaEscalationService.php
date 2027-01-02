<?php

namespace App\Services\SupportTickets;

use App\Models\SupportTicket;
use App\Models\SupportTicketEscalation;
use App\Models\User;
use App\Notifiables\SupportTicketSlaEscalatedEvent;
use App\Services\NotificationService;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Evaluates open support ticket SLA deadlines and records warning/breach escalations (#2361).
 *
 * Idempotency keys `{company}:{ticket}:{sla_type}:{level}` make repeated runs safe.
 */
final class SupportTicketSlaEscalationService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly SupportTicketUserEligibility $eligibility,
        private readonly SupportTicketAutoAssigner $autoAssigner,
    ) {}

    /**
     * @return array{processed: int, warnings: int, breaches: int, created: int, skipped: int, dry_run: bool}
     */
    public function execute(?int $companyId = null, bool $dryRun = false, ?Carbon $now = null): array
    {
        $clock = ($now ?? now())->copy();

        $summary = [
            'processed' => 0,
            'warnings' => 0,
            'breaches' => 0,
            'created' => 0,
            'skipped' => 0,
            'dry_run' => $dryRun,
        ];

        $query = SupportTicket::query()
            ->whereIn('status', SupportTicket::OPEN_STATUSES)
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $response) => $response
                    ->whereNull('first_responded_at')
                    ->whereNotNull('first_response_due_at'))
                    ->orWhere(fn (Builder $resolution) => $resolution
                        ->whereNull('resolved_at')
                        ->whereNotNull('resolution_due_at'));
            })
            ->with(['assignmentRule:id,escalation_target_id']);
        CompanyQueryScope::apply($query, $companyId);

        $query->chunkById(100, function (Collection $tickets) use ($clock, $dryRun, &$summary): void {
            foreach ($tickets as $ticket) {
                $summary['processed']++;
                $pendingEvents = $this->pendingEvents($ticket, $clock);

                if ($pendingEvents === []) {
                    continue;
                }

                if ($dryRun) {
                    foreach ($pendingEvents as $event) {
                        if ($this->escalationExists($event['idempotency_key'])) {
                            $summary['skipped']++;

                            continue;
                        }

                        $bucket = $event['level'] === SupportTicketEscalation::LEVEL_BREACH ? 'breaches' : 'warnings';
                        $summary[$bucket]++;
                        $summary['created']++;
                    }

                    continue;
                }

                $outcome = $this->processTicket($ticket, $clock);
                $summary['warnings'] += $outcome['warnings'];
                $summary['breaches'] += $outcome['breaches'];
                $summary['created'] += $outcome['created'];
                $summary['skipped'] += $outcome['skipped'];
            }
        });

        return $summary;
    }

    /**
     * @return array{warnings: int, breaches: int, created: int, skipped: int}
     */
    private function processTicket(SupportTicket $ticket, Carbon $now): array
    {
        $notifications = [];

        $counts = DB::transaction(function () use ($ticket, $now, &$notifications): array {
            /** @var SupportTicket|null $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->first();

            $result = ['warnings' => 0, 'breaches' => 0, 'created' => 0, 'skipped' => 0];

            if ($locked === null || ! in_array($locked->status, SupportTicket::OPEN_STATUSES, true)) {
                return $result;
            }

            if ($ticket->relationLoaded('assignmentRule')
                && (int) $locked->assignment_rule_id === (int) $ticket->assignment_rule_id) {
                $locked->setRelation('assignmentRule', $ticket->assignmentRule);
            } else {
                $locked->loadMissing('assignmentRule:id,escalation_target_id');
            }

            $pendingEvents = $this->pendingEvents($locked, $now);

            if ($pendingEvents === []) {
                return $result;
            }

            $existingKeys = SupportTicketEscalation::query()
                ->where('support_ticket_id', $locked->id)
                ->pluck('idempotency_key')
                ->all();
            $existing = array_fill_keys($existingKeys, true);

            foreach ($pendingEvents as $event) {
                if (isset($existing[$event['idempotency_key']])) {
                    $result['skipped']++;

                    continue;
                }

                $isBreach = $event['level'] === SupportTicketEscalation::LEVEL_BREACH;
                $previousPriority = (string) $locked->priority;
                $newPriority = $previousPriority;
                $targetUserId = $this->resolveNotificationTarget($locked);

                if ($isBreach) {
                    $newPriority = $this->nextPriority($previousPriority);
                    $locked->escalation_level = (int) $locked->escalation_level + 1;
                    $locked->escalated_at = $now;
                    $locked->priority = $newPriority;
                    $locked->save();
                }

                $escalation = SupportTicketEscalation::query()->firstOrCreate(
                    ['idempotency_key' => $event['idempotency_key']],
                    [
                        'company_id' => $locked->company_id,
                        'branch_id' => $locked->branch_id,
                        'support_ticket_id' => $locked->id,
                        'sla_type' => $event['sla_type'],
                        'level' => $event['level'],
                        'escalated_to_user_id' => $targetUserId,
                        'previous_priority' => $isBreach ? $previousPriority : null,
                        'new_priority' => $isBreach ? $newPriority : null,
                        'notes' => null,
                        'triggered_at' => $now,
                    ],
                );

                if (! $escalation->wasRecentlyCreated) {
                    $result['skipped']++;

                    continue;
                }

                $existing[$event['idempotency_key']] = true;
                $result[$isBreach ? 'breaches' : 'warnings']++;
                $result['created']++;

                if ($targetUserId !== null) {
                    $notifications[] = [
                        'ticket' => $locked->fresh() ?? $locked,
                        'escalation' => $escalation,
                        'target_user_id' => $targetUserId,
                    ];
                }
            }

            return $result;
        });

        foreach ($notifications as $notification) {
            $this->sendNotification(
                $notification['ticket'],
                $notification['escalation'],
                $notification['target_user_id'],
            );
        }

        return $counts;
    }

    /**
     * @return list<array{sla_type: string, level: string, idempotency_key: string}>
     */
    private function pendingEvents(SupportTicket $ticket, Carbon $now): array
    {
        $events = [];

        if ($ticket->first_responded_at === null) {
            $event = $this->evaluateDeadline(
                $ticket,
                SupportTicketEscalation::SLA_TYPE_RESPONSE,
                $ticket->first_response_due_at,
                $now,
            );

            if ($event !== null) {
                $events[] = $event;
            }
        }

        if ($ticket->resolved_at === null) {
            $event = $this->evaluateDeadline(
                $ticket,
                SupportTicketEscalation::SLA_TYPE_RESOLUTION,
                $ticket->resolution_due_at,
                $now,
            );

            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return array{sla_type: string, level: string, idempotency_key: string}|null
     */
    private function evaluateDeadline(
        SupportTicket $ticket,
        string $slaType,
        ?Carbon $deadline,
        Carbon $now,
    ): ?array {
        if ($deadline === null) {
            return null;
        }

        $createdAt = $ticket->created_at ?? $now;
        $totalSeconds = $deadline->getTimestamp() - $createdAt->getTimestamp();

        if ($now->gte($deadline)) {
            $level = SupportTicketEscalation::LEVEL_BREACH;
        } else {
            if ($totalSeconds <= 0) {
                return null;
            }

            $warningAt = $createdAt->copy()->addSeconds((int) floor($totalSeconds * 0.8));

            if ($now->lt($warningAt)) {
                return null;
            }

            $level = SupportTicketEscalation::LEVEL_WARNING;
        }

        return [
            'sla_type' => $slaType,
            'level' => $level,
            'idempotency_key' => sprintf(
                '%d:%d:%s:%s',
                (int) $ticket->company_id,
                (int) $ticket->id,
                $slaType,
                $level,
            ),
        ];
    }

    private function escalationExists(string $idempotencyKey): bool
    {
        return SupportTicketEscalation::query()
            ->where('idempotency_key', $idempotencyKey)
            ->exists();
    }

    private function nextPriority(string $priority): string
    {
        return match ($priority) {
            SupportTicket::PRIORITY_LOW => SupportTicket::PRIORITY_NORMAL,
            SupportTicket::PRIORITY_NORMAL => SupportTicket::PRIORITY_HIGH,
            SupportTicket::PRIORITY_HIGH => SupportTicket::PRIORITY_URGENT,
            default => SupportTicket::PRIORITY_URGENT,
        };
    }

    private function resolveNotificationTarget(SupportTicket $locked): ?int
    {
        $companyId = (int) $locked->company_id;
        $branchId = $locked->branch_id !== null ? (int) $locked->branch_id : null;
        $rule = $locked->assignmentRule;

        if ($rule === null) {
            $rule = $this->autoAssigner->resolveRule(
                $companyId,
                $branchId,
                (string) $locked->category,
                (string) $locked->priority,
            );
        }

        $candidates = [];

        if ($rule?->escalation_target_id !== null) {
            $candidates[] = (int) $rule->escalation_target_id;
        }

        if ($locked->assigned_to_user_id !== null) {
            $candidates[] = (int) $locked->assigned_to_user_id;
        }

        foreach ($candidates as $candidate) {
            if ($this->eligibility->isEligible($candidate, $companyId, $branchId)) {
                return $candidate;
            }
        }

        return null;
    }

    private function sendNotification(
        SupportTicket $ticket,
        SupportTicketEscalation $escalation,
        int $targetUserId,
    ): void {
        try {
            $recipient = User::query()->find($targetUserId);

            if ($recipient === null) {
                return;
            }

            $isBreach = $escalation->level === SupportTicketEscalation::LEVEL_BREACH;
            $slaLabel = $escalation->sla_type === SupportTicketEscalation::SLA_TYPE_RESPONSE
                ? __('support_tickets.escalation.sla_type.response')
                : __('support_tickets.escalation.sla_type.resolution');

            $title = $isBreach
                ? __('support_tickets.notification.sla_breach_title', ['ticket' => $ticket->ticket_number])
                : __('support_tickets.notification.sla_warning_title', ['ticket' => $ticket->ticket_number]);

            $body = $isBreach
                ? __('support_tickets.notification.sla_breach_body', [
                    'ticket' => $ticket->ticket_number,
                    'sla' => $slaLabel,
                ])
                : __('support_tickets.notification.sla_warning_body', [
                    'ticket' => $ticket->ticket_number,
                    'sla' => $slaLabel,
                ]);

            $this->notifications->send(new SupportTicketSlaEscalatedEvent(
                $ticket,
                $escalation->idempotency_key,
                new Collection([$recipient]),
                [
                    'title' => $title,
                    'body' => $body,
                ],
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
