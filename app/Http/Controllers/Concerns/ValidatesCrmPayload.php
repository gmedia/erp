<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Validasi payload CRM setelah pengecekan cabang. Dipanggil controller secara eksplisit
 * agar cek cabang selalu berjalan lebih dulu (lihat CrmLeadController, CrmActivityController).
 */
trait ValidatesCrmPayload
{
    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function validateCrmPayload(Request $request, array $rules): array
    {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }
}
