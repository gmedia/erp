<?php

namespace App\Http\Requests\DataMigration;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi commit cutover lintas batch (T7A-PR4, #1600).
 *
 * Wajib menyertakan `batch_ulids[]` atau `cutover_date` (sama dengan rekonsiliasi dry-run).
 */
class CommitCutoverRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'batch_ulids' => ['sometimes', 'nullable', 'array', 'min:1'],
            'batch_ulids.*' => ['required', 'string', 'distinct'],
            'cutover_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'required_without:batch_ulids'],
        ];
    }
}
