<?php

namespace App\Http\Requests\Projects;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Projects\ProjectRuleSet;

/**
 * Validasi pengakuan pendapatan proyek (T4C-PR3b, #1113). `recognition_date` wajib `Y-m-d`.
 */
class RecognizeProjectRevenueRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(): array
    {
        return [
            'recognition_date' => ['bail', 'required', ProjectRuleSet::DATE_FORMAT],
            'estimated_total_cost' => ProjectRuleSet::money(),
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
