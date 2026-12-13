import { periodClosingColumns } from '@/components/period-closings/PeriodClosingColumns';
import { createPeriodClosingFilterFields } from '@/components/period-closings/PeriodClosingFilters';
import { PeriodClosingForm } from '@/components/period-closings/PeriodClosingForm';
import { PeriodClosingViewModal } from '@/components/period-closings/PeriodClosingViewModal';
import { type PeriodClosing } from '@/types/period-closing';
import { createComplexEntityConfig } from './shared';

export const periodClosingConfig = createComplexEntityConfig<PeriodClosing>({
    entityName: 'Period Closing',
    entityNameKey: 'crud_entity.period_closing',
    entityNamePlural: 'Period Closings',
    description: 'Close accounting periods and carry balances forward.',
    apiEndpoint: '/api/period-closings',
    permissionPrefix: 'period_closing',
    exportEndpoint: '/api/period-closings/export',
    queryKey: ['period-closings'],
    identifierKey: 'ulid',
    titleKey: 'menu.period_closing',
    descriptionKey: 'page.period_closings.description',
    breadcrumbs: [
        {
            title: 'Period Closings',
            titleKey: 'menu.period_closing',
            href: '/period-closings',
        },
    ],
    initialFilters: {
        search: '',
        status: '',
        closing_type: '',
        fiscal_year_id: '',
    },
    columns: periodClosingColumns,
    filterFields: createPeriodClosingFilterFields(),
    formComponent: PeriodClosingForm,
    formType: 'complex',
    entityNameForSearch: 'period closing',
    viewModalComponent: PeriodClosingViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this period closing.',
});
