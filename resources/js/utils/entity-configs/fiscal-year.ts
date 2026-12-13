import { fiscalYearColumns } from '@/components/fiscal-years/FiscalYearColumns';
import { createFiscalYearFilterFields } from '@/components/fiscal-years/FiscalYearFilters';
import { FiscalYearForm } from '@/components/fiscal-years/FiscalYearForm';
import { FiscalYearViewModal } from '@/components/fiscal-years/FiscalYearViewModal';
import { type FiscalYear } from '@/types/entity';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
} from './shared';

export const fiscalYearConfig = createComplexEntityConfig<FiscalYear>({
    entityName: 'Fiscal Year',
    entityNameKey: 'menu.fiscal_year',
    entityNamePlural: 'Fiscal Years',
    description:
        'Accounting periods that scope journals and financial reports.',
    apiEndpoint: '/api/fiscal-years',
    permissionPrefix: 'fiscal_year',
    exportEndpoint: '/api/fiscal-years/export',
    queryKey: ['fiscal-years'],
    identifierKey: 'ulid',
    titleKey: 'page.fiscal_years.title',
    descriptionKey: 'page.fiscal_years.description',
    breadcrumbs: [
        {
            title: 'Fiscal Years',
            titleKey: 'page.fiscal_years.title',
            href: '/fiscal-years',
        },
    ],
    initialFilters: { search: '', status: '' },
    columns: fiscalYearColumns,
    filterFields: createFiscalYearFilterFields(),
    formComponent: FiscalYearForm,
    formType: 'complex',
    entityNameForSearch: 'fiscal year',
    viewModalComponent: FiscalYearViewModal,
    getDeleteMessage: createGenericDeleteMessage('Fiscal Year'),
});
