import { journalEntryColumns } from '@/components/journal-entries/JournalEntryColumns';
import { createJournalEntryFilterFields } from '@/components/journal-entries/JournalEntryFilters';
import { JournalEntryForm } from '@/components/journal-entries/JournalEntryForm';
import { JournalEntryViewModal } from '@/components/journal-entries/JournalEntryViewModal';
import { type JournalEntry } from '@/types/journal-entry';
import { createComplexEntityConfig } from './shared';

export const journalEntryConfig = createComplexEntityConfig<JournalEntry>({
    entityName: 'Journal Entry',
    entityNameKey: 'menu.journal_entry',
    entityNamePlural: 'Journal Entries',
    description: 'Manual journal entries with debit and credit lines.',
    apiEndpoint: '/api/journal-entries',
    permissionPrefix: 'journal_entry',
    exportEndpoint: '/api/journal-entries/export',
    queryKey: ['journal-entries'],
    identifierKey: 'ulid',
    titleKey: 'page.journal_entries.title',
    descriptionKey: 'page.journal_entries.description',
    breadcrumbs: [
        {
            title: 'Journal Entries',
            titleKey: 'page.journal_entries.title',
            href: '/journal-entries',
        },
    ],
    initialFilters: { search: '', status: '', start_date: '', end_date: '' },
    columns: journalEntryColumns,
    filterFields: createJournalEntryFilterFields(),
    formComponent: JournalEntryForm,
    formType: 'complex',
    entityNameForSearch: 'journal entry',
    viewModalComponent: JournalEntryViewModal,
    defaultColumnVisibility: { reference: false, total_debit: false },
    getDeleteMessage: (item: JournalEntry) =>
        `This action cannot be undone. This will permanently delete Journal Entry ${item.entry_number}.`,
});
