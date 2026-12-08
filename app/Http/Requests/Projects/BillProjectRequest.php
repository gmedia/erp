<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Projects\ProjectRuleSet;

/**
 * Validasi penagihan proyek (T4C-PR3b, #1113). Semua aturan diawali `bail`; id berasal dari array integer ketat.
 */
class BillProjectRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'invoice_date' => ProjectRuleSet::date(),
            'date_from' => ProjectRuleSet::date(),
            'date_to' => ProjectRuleSet::date(),
            'tax_group_id' => ['bail', 'sometimes', 'nullable', 'integer:strict', 'exists:tax_groups,id'],
            'entry_ids' => ['bail', 'sometimes', 'nullable', 'array', 'max:500'],
            'entry_ids.*' => ['bail', 'integer:strict', 'min:1'],
            'milestone_ids' => ['bail', 'sometimes', 'nullable', 'array', 'max:100'],
            'milestone_ids.*' => ['bail', 'integer:strict', 'min:1'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
