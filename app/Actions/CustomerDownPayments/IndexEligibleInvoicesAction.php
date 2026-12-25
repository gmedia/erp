<?php

namespace App\Actions\CustomerDownPayments;

use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Faktur terbuka pelanggan uang muka ini, dengan mata uang yang sama. Jatuh tempo paling lama lebih dulu.
 */
class IndexEligibleInvoicesAction
{
    /**
     * @param  int|null  $branchId  cabang yang boleh dilihat pengguna; null = semua cabang perusahaan uang muka
     */
    public function execute(CustomerDownPayment $downPayment, ?int $branchId, int $perPage): LengthAwarePaginator
    {
        $query = CustomerInvoice::query()
            ->with('branch:id,name')
            ->where('customer_id', $downPayment->customer_id)
            ->where('currency', $downPayment->currency)
            ->whereIn('status', CustomerDownPaymentAllocationWorkflowAction::OPEN_INVOICE_STATUSES)
            ->where('amount_due', '>', 0);
        CompanyQueryScope::apply($query, $downPayment->company_id);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $query->orderBy('due_date')->orderBy('id')->paginate($perPage);
    }
}
