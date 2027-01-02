<?php

namespace App\Http\Resources\SupportTickets;

use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SupportTicket
 */
class SupportTicketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'ticket_number' => $this->ticket_number,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null),
            'customer_id' => $this->customer_id,
            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => $this->customer->id,
                'ulid' => $this->customer->ulid,
                'name' => $this->customer->name,
            ] : null),
            'customer_invoice_id' => $this->customer_invoice_id,
            'customer_invoice' => $this->whenLoaded('customerInvoice', fn () => $this->customerInvoice ? [
                'id' => $this->customerInvoice->id,
                'ulid' => $this->customerInvoice->ulid,
                'invoice_number' => $this->customerInvoice->invoice_number,
            ] : null),
            'sales_order_id' => $this->sales_order_id,
            'sales_order' => $this->whenLoaded('salesOrder', fn () => $this->salesOrder ? [
                'id' => $this->salesOrder->id,
                'ulid' => $this->salesOrder->ulid,
                'order_number' => $this->salesOrder->order_number,
            ] : null),
            'assigned_to_user_id' => $this->assigned_to_user_id,
            'assignee' => $this->whenLoaded('assignee', fn () => $this->assignee ? [
                'id' => $this->assignee->id,
                'name' => $this->assignee->name,
            ] : null),
            'created_by_user_id' => $this->created_by_user_id,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
            'portal_account_id' => $this->portal_account_id,
            'portal_account' => $this->whenLoaded('portalAccount', fn () => $this->portalAccount ? [
                'id' => $this->portalAccount->id,
                'name' => $this->portalAccount->name,
                'email' => $this->portalAccount->email,
            ] : null),
            'assignment_rule_id' => $this->assignment_rule_id,
            'assignment_rule' => $this->whenLoaded('assignmentRule', fn () => $this->assignmentRule ? [
                'id' => $this->assignmentRule->id,
                'ulid' => $this->assignmentRule->ulid,
                'name' => $this->assignmentRule->name,
            ] : null),
            'escalation_level' => $this->escalation_level,
            'escalated_at' => $this->escalated_at?->toIso8601String(),
            'subject' => $this->subject,
            'description' => $this->description,
            'category' => $this->category,
            'priority' => $this->priority,
            'status' => $this->status,
            'first_response_due_at' => $this->first_response_due_at->toIso8601String(),
            'resolution_due_at' => $this->resolution_due_at->toIso8601String(),
            'first_responded_at' => $this->first_responded_at?->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'sla_state' => $this->slaState(),
            'allowed_transitions' => SupportTicket::TRANSITIONS[$this->status] ?? [],
            'comments_count' => $this->whenCounted('comments'),
            'comments' => SupportTicketCommentResource::collection($this->whenLoaded('comments')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
