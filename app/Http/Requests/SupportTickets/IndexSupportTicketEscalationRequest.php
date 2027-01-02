<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicketEscalation;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class IndexSupportTicketEscalationRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', StrictPositiveInt::rule()],
            'level' => ['nullable', 'string', Rule::in(SupportTicketEscalation::LEVELS)],
            'sla_type' => ['nullable', 'string', Rule::in(SupportTicketEscalation::SLA_TYPES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
