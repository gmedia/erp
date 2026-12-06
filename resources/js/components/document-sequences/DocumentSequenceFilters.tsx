import {
    createBinaryStatusFilterField,
    createBranchFilterField,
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
    createBinaryStatusFilterField(
        'is_active',
        { key: 'column.status', fallback: 'Status' },
        '1',
        '0',
        { key: 'filter.filter_by_status', fallback: 'Filter by status' },
    ),
];
