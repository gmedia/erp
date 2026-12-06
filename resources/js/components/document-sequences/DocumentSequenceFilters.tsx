import {
    activeInactiveStatusOptions,
    createBranchFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';

export const createDocumentSequenceFilterFields = (): FieldDescriptor[] => [
    createTextFilterField(
        'search',
        { key: 'column.search', fallback: 'Search' },
        {
            key: 'page.document_sequences.search_placeholder',
            fallback: 'Search document sequences...',
        },
    ),
    createBranchFilterField(),
    createSelectFilterField(
        'is_active',
        { key: 'column.status', fallback: 'Status' },
        activeInactiveStatusOptions,
        { key: 'filter.filter_by_status', fallback: 'Filter by status' },
    ),
];
