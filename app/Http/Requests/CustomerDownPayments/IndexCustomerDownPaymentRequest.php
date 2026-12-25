<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\BaseListingRequest;
use App\Models\CustomerDownPayment;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class IndexCustomerDownPaymentRequest extends BaseListingRequest
{
    /** @var list<string> */
    public const SORTS = [
        'id', 'dp_number', 'dp_date', 'customer_id', 'branch_id', 'payment_method', 'currency', 'amount', 'total_amount',
        'applied_amount', 'status', 'created_at', 'updated_at',
    ];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            // Tanpa `exists`: id milik perusahaan lain menghasilkan daftar kosong, bukan jawaban yang membedakannya.
            'customer_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'branch_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'status' => ['nullable', 'string', Rule::in(CustomerDownPayment::STATUSES)],
            'dp_date_from' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'dp_date_to' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dp_date_from'],
            ...$this->listingSortRules(implode(',', self::SORTS)),
            ...$this->paginationRules(),
        ];
    }
}
