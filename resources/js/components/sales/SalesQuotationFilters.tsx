'use client';

import {
    createCustomerFinancialFilterFields,
    createSelectFilterFields,
    createStatusFilterConfig,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';

export function createSalesQuotationFilterFields(): FieldDescriptor[] {
    const statusOptions = translatedOptions('status.', [
        ['draft', 'Draft'],
        ['pending_approval', 'Pending Approval'],
        ['approved', 'Approved'],
        ['sent', 'Sent'],
        ['accepted', 'Accepted'],
        ['rejected', 'Rejected'],
        ['expired', 'Expired'],
        ['converted', 'Converted'],
        ['cancelled', 'Cancelled'],
    ]);

    return [
        ...createCustomerFinancialFilterFields({
            key: 'page.sales_quotations.search_placeholder',
            fallback: 'Search quotation number or notes...',
        }),
        ...createSelectFilterFields([createStatusFilterConfig(statusOptions)]),
    ];
}
