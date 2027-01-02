<?php

namespace App\Services\SupportTickets;

use App\Models\SupportTicket;
use App\Models\SupportTicketAssignmentRule;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves the highest-precedence active routing rule for a new support ticket (#2361).
 *
 * Specific branch/category/priority matches outrank wildcards; ties break on
 * lowest `sort_order` and then lowest `id`. Rules whose assignee is no longer
 * eligible for the company are skipped.
 */
final class SupportTicketAutoAssigner
{
    public function __construct(
        private readonly SupportTicketUserEligibility $eligibility,
    ) {}

    public function resolveRule(
        int $companyId,
        ?int $branchId,
        string $category,
        string $priority,
    ): ?SupportTicketAssignmentRule {
        $rules = SupportTicketAssignmentRule::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where(function (Builder $query) use ($branchId): void {
                if ($branchId === null) {
                    $query->whereNull('branch_id');
                } else {
                    $query->where('branch_id', $branchId)->orWhereNull('branch_id');
                }
            })
            ->where(fn (Builder $query) => $query->where('category', $category)->orWhereNull('category'))
            ->where(fn (Builder $query) => $query->where('priority', $priority)->orWhereNull('priority'))
            ->orderByRaw('(branch_id IS NULL) ASC')
            ->orderByRaw('(category IS NULL) ASC')
            ->orderByRaw('(priority IS NULL) ASC')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            if ($this->eligibility->isEligible((int) $rule->assignee_id, $companyId, $branchId)) {
                return $rule;
            }
        }

        return null;
    }

    public function assignIfUnassigned(SupportTicket $ticket): bool
    {
        if ($ticket->assigned_to_user_id !== null) {
            return false;
        }

        $rule = $this->resolveRule(
            (int) $ticket->company_id,
            $ticket->branch_id !== null ? (int) $ticket->branch_id : null,
            (string) $ticket->category,
            (string) $ticket->priority,
        );

        if ($rule === null) {
            return false;
        }

        $ticket->assigned_to_user_id = $rule->assignee_id;
        $ticket->assignment_rule_id = $rule->id;
        $ticket->save();

        return true;
    }
}
