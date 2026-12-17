<?php

namespace App\Http\Requests\DataMigration;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi rollback grup cutover (T7A-PR4, #1600): `batch_ulids[]` wajib (batch berstatus `committed`).
 */
class RollbackCutoverRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'batch_ulids' => ['required', 'array', 'min:1'],
            'batch_ulids.*' => ['required', 'string', 'distinct'],
        ];
    }
}
