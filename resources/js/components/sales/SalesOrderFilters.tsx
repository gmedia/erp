'use client';

import {
    createCustomerFinancialFilterFields,
    createSelectFilterFields,
    createStatusFilterConfig,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';

export function createSalesOrderFilterFields(): FieldDescriptor[] {
    const statusOptions = translatedOptions('status.', [
        ['draft', 'Draft'],
        ['pending_approval', 'Pending Approval'],
        ['confirmed', 'Confirmed'],
        ['partially_delivered', 'Partially Delivered'],
        ['delivered', 'Delivered'],
        ['partially_billed', 'Partially Billed'],
        ['completed', 'Completed'],
        ['cancelled', 'Cancelled'],
    ]);

    return [
        ...createCustomerFinancialFilterFields({
            key: 'page.sales_orders.search_placeholder',
            fallback: 'Search order number or notes...',
        }),
        ...createSelectFilterFields([createStatusFilterConfig(statusOptions)]),
    ];
}
