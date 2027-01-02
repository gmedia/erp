<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Models\SupportTicket;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

abstract class AbstractSupportTicketAssignmentRuleRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => $this->withSometimes(['required', 'string', 'max:150']),
            'branch_id' => $this->withSometimes([
                'nullable',
                'integer',
                StrictPositiveInt::rule(),
                Rule::exists('branches', 'id'),
            ]),
            'category' => $this->withSometimes([
                'nullable',
                'string',
                Rule::in(SupportTicket::CATEGORIES),
            ]),
            'priority' => $this->withSometimes([
                'nullable',
                'string',
                Rule::in(SupportTicket::PRIORITIES),
            ]),
            'assignee_id' => $this->withSometimes([
                'required',
                'integer',
                StrictPositiveInt::rule(),
                Rule::exists('users', 'id'),
            ]),
            'escalation_target_id' => $this->withSometimes([
                'nullable',
                'integer',
                StrictPositiveInt::rule(),
                Rule::exists('users', 'id'),
            ]),
            'sort_order' => $this->withSometimes(['nullable', 'integer', 'min:0', 'max:1000000']),
            'is_active' => $this->withSometimes(['boolean']),
        ];
    }

    abstract protected function usesSometimes(): bool;
}
