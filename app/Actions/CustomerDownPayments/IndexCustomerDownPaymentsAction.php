<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Domain\CustomerDownPayments\CustomerDownPaymentFilterService;
use App\Http\Requests\CustomerDownPayments\IndexCustomerDownPaymentRequest;
use App\Models\CustomerDownPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexCustomerDownPaymentsAction
{
    use InteractsWithIndexRequest;

    public function __construct(
        private readonly CustomerDownPaymentFilterService $filterService,
    ) {}

    public function execute(IndexCustomerDownPaymentRequest $request, ?int $companyId = null): LengthAwarePaginator
    {
        $query = CustomerDownPayment::query()->with(CustomerDownPayment::RESOURCE_RELATIONS);
        $this->scopeToCompany($query, $companyId);

        if ($request->filled('search')) {
            $this->filterService->applySearch(
                $query,
                $request->string('search')->toString(),
                ['dp_number', 'reference'],
                ['customer' => ['name']],
            );
        }

        return $this->handleFilteredIndexRequest(
            $request,
            $query,
            $this->filterService,
            ['customer_id', 'branch_id', 'status', 'dp_date_from', 'dp_date_to'],
            'created_at',
            IndexCustomerDownPaymentRequest::SORTS,
        );
    }
}
