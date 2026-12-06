'use client';

import {
    createBranchFilterField,
    createSelectFilterFields,
    createStatusFilterConfig,
    createTextFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';

export function createSalesReturnFilterFields(): FieldDescriptor[] {
    const statusOptions = translatedOptions('status.', [
        ['draft', 'Draft'],
        ['confirmed', 'Confirmed'],
        ['cancelled', 'Cancelled'],
    ]);

    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.sales_returns.search_placeholder',
                fallback: 'Search sales returns...',
            },
        ),
        createBranchFilterField(),
        ...createSelectFilterFields([createStatusFilterConfig(statusOptions)]),
    ];
}
