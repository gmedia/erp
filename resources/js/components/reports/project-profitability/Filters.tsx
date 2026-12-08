import {
    createAsyncSelectFilterField,
    createBranchFilterField,
    createDateFilterFields,
    createFilterFieldStatusSelect,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PROJECT_STATUS_OPTIONS } from '@/components/projects/project-types';

export function createProjectProfitabilityFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'filter_field.search', fallback: 'Search' },
            {
                key: 'page.project_profitability.search_placeholder',
                fallback: 'Search project number or name...',
            },
        ),
        createBranchFilterField(),
        createFilterFieldStatusSelect(PROJECT_STATUS_OPTIONS),
        createAsyncSelectFilterField(
            'customer_id',
            { key: 'column.customer', fallback: 'Customer' },
            '/api/customers',
            {
                key: 'page.projects.all_customers',
                fallback: 'All customers',
            },
        ),
        ...createDateFilterFields([
            {
                name: 'date_from',
                label: {
                    key: 'page.project_profitability.date_from',
                    fallback: 'Period from',
                },
                placeholder: {
                    key: 'page.project_profitability.date_from',
                    fallback: 'Period from',
                },
            },
            {
                name: 'date_to',
                label: {
                    key: 'page.project_profitability.date_to',
                    fallback: 'Period to',
                },
                placeholder: {
                    key: 'page.project_profitability.date_to',
                    fallback: 'Period to',
                },
            },
        ]),
    ];
}
