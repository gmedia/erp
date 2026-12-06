import {
    createBranchFilterField,
    createTextFilterField,
    createWarehouseFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';

export const createReorderPointFilterFields = (): FieldDescriptor[] => [
    createTextFilterField(
        'search',
        { key: 'column.search', fallback: 'Search' },
        {
            key: 'page.reorder_points.search_placeholder',
            fallback: 'Search product or warehouse...',
        },
    ),
    createWarehouseFilterField(),
    createBranchFilterField(),
];
