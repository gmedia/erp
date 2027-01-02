<?php

namespace App\Http\Requests\SupportTickets;

class UpdateSupportTicketAssignmentRuleRequest extends AbstractSupportTicketAssignmentRuleRequest
{
    protected function usesSometimes(): bool
    {
        return true;
    }
}
