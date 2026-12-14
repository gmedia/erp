import { creditNoteColumns } from '@/components/credit-notes/CreditNoteColumns';
import { createCreditNoteFilterFields } from '@/components/credit-notes/CreditNoteFilters';
import { CreditNoteForm } from '@/components/credit-notes/CreditNoteForm';
import { CreditNoteViewModal } from '@/components/credit-notes/CreditNoteViewModal';
import { type CreditNote } from '@/types/credit-note';
import { createComplexEntityConfig } from './shared';

export const creditNoteConfig = createComplexEntityConfig<CreditNote>({
    entityName: 'Credit Note',
    entityNameKey: 'crud_entity.credit_note',
    entityNamePlural: 'Credit Notes',
    description: 'Credit notes that reduce customer invoice balances.',
    apiEndpoint: '/api/credit-notes',
    permissionPrefix: 'credit_note',
    exportEndpoint: '/api/credit-notes/export',
    queryKey: ['credit-notes'],
    identifierKey: 'ulid',
    titleKey: 'menu.credit_note',
    descriptionKey: 'page.credit_notes.description',
    breadcrumbs: [
        {
            title: 'Credit Notes',
            titleKey: 'menu.credit_note',
            href: '/credit-notes',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        reason: '',
        status: '',
        credit_note_date_from: '',
        credit_note_date_to: '',
    },
    columns: creditNoteColumns,
    defaultColumnVisibility: {
        reason: false,
    },
    filterFields: createCreditNoteFilterFields(),
    formComponent: CreditNoteForm,
    formType: 'complex',
    entityNameForSearch: 'credit note',
    viewModalComponent: CreditNoteViewModal,
    getDeleteMessage: (item: { credit_note_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete credit note ${item.credit_note_number}.`,
});
