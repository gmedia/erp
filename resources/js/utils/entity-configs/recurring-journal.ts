import { recurringJournalColumns } from '@/components/recurring-journals/RecurringJournalColumns';
import { createRecurringJournalFilterFields } from '@/components/recurring-journals/RecurringJournalFilters';
import { RecurringJournalForm } from '@/components/recurring-journals/RecurringJournalForm';
import { RecurringJournalViewModal } from '@/components/recurring-journals/RecurringJournalViewModal';
import { type RecurringJournal } from '@/types/recurring-journal';
import { createComplexEntityConfig } from './shared';

export const recurringJournalConfig =
    createComplexEntityConfig<RecurringJournal>({
        entityName: 'Recurring Journal',
        entityNameKey: 'crud_entity.recurring_journal',
        entityNamePlural: 'Recurring Journals',
        description: 'Templates for journals that repeat on a schedule.',
        apiEndpoint: '/api/recurring-journals',
        permissionPrefix: 'recurring_journal',
        exportEndpoint: '/api/recurring-journals/export',
        queryKey: ['recurring-journals'],
        identifierKey: 'ulid',
        titleKey: 'menu.recurring_journal',
        descriptionKey: 'page.recurring_journals.description',
        breadcrumbs: [
            {
                title: 'Recurring Journals',
                titleKey: 'menu.recurring_journal',
                href: '/recurring-journals',
            },
        ],
        initialFilters: { search: '', frequency: '', is_active: '' },
        columns: recurringJournalColumns,
        defaultColumnVisibility: {
            created_at: false,
        },
        filterFields: createRecurringJournalFilterFields(),
        formComponent: RecurringJournalForm,
        formType: 'complex',
        entityNameForSearch: 'recurring journal',
        viewModalComponent: RecurringJournalViewModal,
        getDeleteMessage: (item: { name?: string }) =>
            `This action cannot be undone. This will permanently delete recurring journal ${item.name}.`,
    });
