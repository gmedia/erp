import {
    activeInactiveStatusOptions,
    createBranchFilterField,
    createCustomerCategoryFilterField,
    createProductFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';

export const createProductPriceFilterFields = (): FieldDescriptor[] => [
    createTextFilterField(
        'search',
        { key: 'column.search', fallback: 'Search' },
        {
            key: 'page.product_prices.search_placeholder',
            fallback: 'Search product prices...',
        },
    ),
    createProductFilterField(),
    createCustomerCategoryFilterField(),
    createBranchFilterField(),
    createSelectFilterField(
        'is_active',
        { key: 'column.status', fallback: 'Status' },
        activeInactiveStatusOptions,
        { key: 'filter.filter_by_status', fallback: 'Filter by status' },
    ),
];
