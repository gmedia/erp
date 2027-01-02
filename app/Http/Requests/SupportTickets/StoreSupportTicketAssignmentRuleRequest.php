<?php

namespace App\Http\Requests\SupportTickets;

class StoreSupportTicketAssignmentRuleRequest extends AbstractSupportTicketAssignmentRuleRequest
{
    protected function usesSometimes(): bool
    {
        return false;
    }
}
