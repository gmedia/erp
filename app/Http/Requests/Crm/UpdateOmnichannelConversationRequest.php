<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OmnichannelConversation;
use Illuminate\Validation\Rule;

/**
 * Validasi PATCH percakapan omnichannel: penugasan, status, dan tautan CRM
 * (T6C-CRM-PR3, #1454). Kecocokan perusahaan/cabang tautan diperiksa controller
 * setelah validasi dasar agar tidak membocorkan keberadaan record.
 */
class UpdateOmnichannelConversationRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'assigned_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'status' => ['sometimes', 'required', 'string', Rule::in(OmnichannelConversation::STATUSES)],
            'crm_lead_id' => ['sometimes', 'nullable', 'integer', 'exists:crm_leads,id'],
            'crm_opportunity_id' => ['sometimes', 'nullable', 'integer', 'exists:crm_opportunities,id'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor();
    }
}
