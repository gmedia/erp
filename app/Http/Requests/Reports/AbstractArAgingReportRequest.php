<?php

namespace App\Http\Requests\Reports;

use App\Http\Requests\Reports\Concerns\ForcesBranchScopeOnReportRequest;
use Illuminate\Validation\Rule;

abstract class AbstractArAgingReportRequest extends AbstractReportRequest
{
    use ForcesBranchScopeOnReportRequest;

    private const STATUS_VALUES = [
        'draft', 'sent', 'partially_paid', 'paid', 'overdue', 'cancelled', 'void',
    ];

    protected function arAgingRules(): array
    {
        return array_merge(
            $this->searchRules(),
            [
                'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
                'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
                'status' => ['nullable', 'string', Rule::in(self::STATUS_VALUES)],
                'as_of_date' => ['nullable', 'date'],
                'currency_mode' => ['nullable', 'string', 'in:original,base'],
            ],
            $this->dateRangeRules(),
            $this->sortByEnumRules([
                'invoice_number',
                'customer_invoice_invoice_number',
                'invoice_date',
                'customer_invoice_invoice_date',
                'due_date',
                'customer_invoice_due_date',
                'status',
                'customer_invoice_status',
                'customer_name',
                'branch_name',
                'grand_total',
                'amount_received',
                'credit_note_amount',
                'down_payment_applied',
                'amount_due',
                'aging_current',
                'aging_1_30',
                'aging_31_60',
                'aging_61_90',
                'aging_over_90',
            ]),
            $this->sortDirectionRules(),
        );
    }
}
