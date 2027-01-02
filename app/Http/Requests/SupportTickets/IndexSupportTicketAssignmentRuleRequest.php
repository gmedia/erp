<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicket;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class IndexSupportTicketAssignmentRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', StrictPositiveInt::rule()],
            'is_active' => ['nullable', 'string', Rule::in(['0', '1', 'true', 'false'])],
            'category' => ['nullable', 'string', Rule::in(SupportTicket::CATEGORIES)],
            'priority' => ['nullable', 'string', Rule::in(SupportTicket::PRIORITIES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
