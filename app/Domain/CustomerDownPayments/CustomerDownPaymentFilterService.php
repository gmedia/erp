<?php

namespace App\Domain\CustomerDownPayments;

use App\Domain\Concerns\BaseFilterService;
use App\Models\CustomerDownPayment;
use Illuminate\Database\Eloquent\Builder;

class CustomerDownPaymentFilterService
{
    use BaseFilterService;

    /**
     * @param  Builder<CustomerDownPayment>  $query
     * @param  array<string, mixed>  $filters
     */
    public function applyAdvancedFilters(Builder $query, array $filters): void
    {
        $this->applyConfiguredFilters(
            $query,
            $filters,
            ['customer_id' => 'customer_id', 'branch_id' => 'branch_id', 'status' => 'status'],
            ['dp_date' => ['from' => 'dp_date_from', 'to' => 'dp_date_to']],
        );
    }
}
