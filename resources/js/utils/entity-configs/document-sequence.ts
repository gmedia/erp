import {
    documentSequenceColumns,
    type DocumentSequence,
} from '@/components/document-sequences/DocumentSequenceColumns';
import { DocumentSequenceDialog } from '@/components/document-sequences/DocumentSequenceDialog';
import { createDocumentSequenceFilterFields } from '@/components/document-sequences/DocumentSequenceFilters';
import { createComplexEntityConfig } from './shared';

export const documentSequenceConfig =
    createComplexEntityConfig<DocumentSequence>({
        entityName: 'Document Sequence',
        entityNameKey: 'menu.document_sequence',
        entityNamePlural: 'Document Sequences',
        description:
            'Numbering rules for generated document numbers, with a preview of the next number.',
        apiEndpoint: '/api/document-sequences',
        exportEndpoint: '',
        queryKey: ['document-sequences'],
        identifierKey: 'ulid',
        titleKey: 'page.document_sequences.title',
        descriptionKey: 'page.document_sequences.description',
        breadcrumbs: [
            {
                title: 'Document Sequences',
                titleKey: 'page.document_sequences.title',
                href: '/document-sequences',
            },
        ],
        initialFilters: { search: '' },
        columns: documentSequenceColumns,
        filterFields: createDocumentSequenceFilterFields(),
        formComponent: DocumentSequenceDialog,
        formType: 'complex',
        entityNameForSearch: 'document sequence',
        permissionPrefix: 'document_sequence',
        getDeleteMessage: (item: DocumentSequence) =>
            `This action cannot be undone. This will permanently delete the numbering rule for ${item.document_type}.`,
    });
