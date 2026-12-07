import {
    createBranchFilterField,
    createDateRangeFilterFields,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import {
    ALLOCATION_METHOD_OPTIONS,
    LANDED_COST_STATUS_OPTIONS,
} from '@/components/landed-costs/landed-cost-helpers';

const STATUS_FILTER_OPTIONS = LANDED_COST_STATUS_OPTIONS.map((value) => ({
    value,
    label: { key: `status.${value}`, fallback: value },
}));

const METHOD_FILTER_OPTIONS = ALLOCATION_METHOD_OPTIONS.map((option) => ({
    value: option.value,
    label: { key: option.key, fallback: option.fallback },
}));

export const createLandedCostFilterFields = (): FieldDescriptor[] => [
    createTextFilterField(
        'search',
        { key: 'column.search', fallback: 'Search' },
        {
            key: 'page.landed_costs.search_placeholder',
            fallback: 'Search landed cost number',
        },
    ),
    createBranchFilterField(),
    createSelectFilterField(
        'status',
        { key: 'page.landed_costs.status', fallback: 'Status' },
        STATUS_FILTER_OPTIONS,
        { key: 'page.landed_costs.all_statuses', fallback: 'All statuses' },
    ),
    createSelectFilterField(
        'allocation_method',
        {
            key: 'page.landed_costs.allocation_method',
            fallback: 'Allocation Method',
        },
        METHOD_FILTER_OPTIONS,
        { key: 'page.landed_costs.all_methods', fallback: 'All methods' },
    ),
    ...createDateRangeFilterFields(
        { key: 'page.landed_costs.date_from', fallback: 'From date' },
        { key: 'page.landed_costs.date_to', fallback: 'To date' },
    ),
];
