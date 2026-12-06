'use client';

import {
    createCustomerFinancialFilterFields,
    createSelectFilterFields,
    createStatusFilterConfig,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';

export function createDeliveryOrderFilterFields(): FieldDescriptor[] {
    const statusOptions = translatedOptions('status.', [
        ['draft', 'Draft'],
        ['dispatched', 'Dispatched'],
        ['delivered', 'Delivered'],
        ['cancelled', 'Cancelled'],
    ]);

    return [
        ...createCustomerFinancialFilterFields({
            key: 'page.delivery_orders.search_placeholder',
            fallback: 'Search delivery number, driver, or tracking...',
        }),
        ...createSelectFilterFields([createStatusFilterConfig(statusOptions)]),
    ];
}
