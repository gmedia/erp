<?php

declare(strict_types=1);

namespace App\Actions\SupportTickets;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\PortalAccount;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\SupportTicketEscalation;
use App\Models\User;
use App\Services\SupportTickets\SupportTicketAutoAssigner;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\DB;

/**
 * Business workflows for customer support tickets (#2291).
 */
final class SupportTicketAction
{
    public const DOCUMENT_TYPE = 'support_ticket';

    public const NUMBER_PREFIX = 'TKT';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly SupportTicketAutoAssigner $autoAssigner,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(
        array $data,
        int $companyId,
        ?int $branchId,
        ?User $staffActor = null,
        ?PortalAccount $portalAccount = null,
    ): SupportTicket {
        return TransactionRetrier::run(function () use ($data, $companyId, $branchId, $staffActor, $portalAccount): SupportTicket {
            $now = now();
            $category = (string) ($data['category'] ?? SupportTicket::CATEGORY_GENERAL);
            $priority = (string) ($data['priority'] ?? SupportTicket::PRIORITY_NORMAL);
            $deadlines = SupportTicket::computeSlaDeadlines($priority, $now);

            $assignedToUserId = $data['assigned_to_user_id'] ?? null;
            $assignmentRuleId = null;

            if ($assignedToUserId === null) {
                $rule = $this->autoAssigner->resolveRule($companyId, $branchId, $category, $priority);

                if ($rule !== null) {
                    $assignedToUserId = $rule->assignee_id;
                    $assignmentRuleId = $rule->id;
                }
            }

            $ticketNumber = $this->numbers->execute(
                documentType: self::DOCUMENT_TYPE,
                prefix: self::NUMBER_PREFIX,
                branchId: null,
                date: $now,
                companyId: $companyId,
                existingModel: SupportTicket::class,
                numberColumn: 'ticket_number',
            );

            return SupportTicket::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'ticket_number' => $ticketNumber,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_invoice_id' => $data['customer_invoice_id'] ?? null,
                'sales_order_id' => $data['sales_order_id'] ?? null,
                'assigned_to_user_id' => $assignedToUserId,
                'assignment_rule_id' => $assignmentRuleId,
                'created_by_user_id' => $staffActor?->id,
                'portal_account_id' => $portalAccount?->id,
                'subject' => $data['subject'],
                'description' => $data['description'],
                'category' => $category,
                'priority' => $priority,
                'status' => SupportTicket::STATUS_OPEN,
                'first_response_due_at' => $deadlines['first_response_due_at'],
                'resolution_due_at' => $deadlines['resolution_due_at'],
            ]);
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SupportTicket $ticket, array $data): SupportTicket
    {
        return DB::transaction(function () use ($ticket, $data): SupportTicket {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ApiErrorException::translated(422, 'support_ticket.closed', 'support_ticket.error.closed');
            }

            $priorityChanged = array_key_exists('priority', $data) && $data['priority'] !== $locked->priority;
            $locked->fill($data);

            if ($priorityChanged) {
                $baseTime = $locked->created_at ?? now();
                $deadlines = SupportTicket::computeSlaDeadlines((string) $locked->priority, $baseTime);

                if ($locked->first_responded_at === null) {
                    $locked->first_response_due_at = $deadlines['first_response_due_at'];
                }

                if ($locked->resolved_at === null) {
                    $locked->resolution_due_at = $deadlines['resolution_due_at'];
                }
            }

            $locked->save();

            return $locked;
        });
    }

    public function delete(SupportTicket $ticket): void
    {
        DB::transaction(function () use ($ticket): void {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== SupportTicket::STATUS_OPEN) {
                throw ApiErrorException::translated(
                    422,
                    'support_ticket.only_open_deletable',
                    'support_ticket.error.only_open_deletable',
                );
            }

            if (SupportTicketEscalation::query()->where('support_ticket_id', $locked->id)->exists()) {
                throw ApiErrorException::translated(
                    422,
                    'support_ticket.has_escalations',
                    'support_ticket.error.has_escalations',
                );
            }

            $locked->delete();
        });
    }

    public function transition(SupportTicket $ticket, string $toStatus): SupportTicket
    {
        return DB::transaction(function () use ($ticket, $toStatus): SupportTicket {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canTransitionTo($toStatus)) {
                throw ApiErrorException::translated(
                    422,
                    'support_ticket.invalid_transition',
                    'support_ticket.error.invalid_transition',
                    [
                        'from' => __('support_tickets.status.' . $locked->status),
                        'to' => __('support_tickets.status.' . $toStatus),
                    ],
                );
            }

            $now = now();
            $locked->status = $toStatus;

            if ($toStatus === SupportTicket::STATUS_RESOLVED) {
                $locked->resolved_at ??= $now;
            } elseif ($toStatus === SupportTicket::STATUS_CLOSED) {
                $locked->resolved_at ??= $now;
                $locked->closed_at = $now;
            } elseif ($toStatus === SupportTicket::STATUS_IN_PROGRESS) {
                $locked->resolved_at = null;
            }

            $locked->save();

            return $locked;
        });
    }

    public function addStaffComment(
        SupportTicket $ticket,
        User $actor,
        string $body,
        bool $isInternal = false,
    ): SupportTicketComment {
        return DB::transaction(function () use ($ticket, $actor, $body, $isInternal): SupportTicketComment {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ApiErrorException::translated(422, 'support_ticket.closed', 'support_ticket.error.closed');
            }

            $comment = SupportTicketComment::query()->create([
                'support_ticket_id' => $locked->id,
                'company_id' => $locked->company_id,
                'author_type' => SupportTicketComment::AUTHOR_STAFF,
                'author_user_id' => $actor->id,
                'body' => $body,
                'is_internal' => $isInternal,
            ]);

            if (! $isInternal && $locked->first_responded_at === null) {
                $locked->first_responded_at = now();
                $locked->save();
            }

            return $comment;
        });
    }

    public function addCustomerComment(
        SupportTicket $ticket,
        PortalAccount $account,
        string $body,
    ): SupportTicketComment {
        return DB::transaction(function () use ($ticket, $account, $body): SupportTicketComment {
            /** @var SupportTicket $locked */
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ApiErrorException::translated(422, 'support_ticket.closed', 'support_ticket.error.closed');
            }

            return SupportTicketComment::query()->create([
                'support_ticket_id' => $locked->id,
                'company_id' => $locked->company_id,
                'author_type' => SupportTicketComment::AUTHOR_CUSTOMER,
                'portal_account_id' => $account->id,
                'body' => $body,
                'is_internal' => false,
            ]);
        });
    }
}
