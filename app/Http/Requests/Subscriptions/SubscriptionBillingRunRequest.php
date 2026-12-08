<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi pratinjau / eksekusi penagihan langganan dan pengakuan pendapatan ditangguhkan (T4A-PR2b, #1090).
 *
 * `as_of_date` wajib `Y-m-d` ketat. `async` hanya dipakai eksekusi penagihan (antrean bila true).
 */
class SubscriptionBillingRunRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'as_of_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'async' => ['bail', 'nullable', 'boolean'],
        ];
    }
}
