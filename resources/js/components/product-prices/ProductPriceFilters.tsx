import {
    createAsyncSelectFilterField,
    createBinaryStatusFilterField,
    createBranchFilterField,
    createProductFilterField,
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
    createAsyncSelectFilterField(
        'customer_category_id',
        { key: 'column.category', fallback: 'Category' },
        '/api/customer-categories',
        { key: 'filter.select_category_party', fallback: 'Select Category' },
    ),
    createBranchFilterField(),
    createBinaryStatusFilterField(
        'is_active',
        { key: 'column.status', fallback: 'Status' },
        '1',
        '0',
        { key: 'filter.filter_by_status', fallback: 'Filter by status' },
    ),
];
