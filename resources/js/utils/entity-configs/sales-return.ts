import { salesReturnColumns } from '@/components/sales/SalesReturnColumns';
import { createSalesReturnFilterFields } from '@/components/sales/SalesReturnFilters';
import { SalesReturnFormDialog } from '@/components/sales/SalesReturnFormDialog';
import { SalesReturnViewModal } from '@/components/sales/SalesReturnViewModal';
import { type SalesReturn } from '@/types/sales-return';
import { createComplexEntityConfig } from './shared';

export const salesReturnConfig = createComplexEntityConfig<SalesReturn>({
    entityName: 'Sales Returns',
    entityNameKey: 'menu.sales_return',
    entityNamePlural: 'Sales Returns',
    description:
        'Customer returns against a delivery order, with stock, COGS, and credit note posting.',
    apiEndpoint: '/api/sales-returns',
    exportEndpoint: '',
    queryKey: ['sales-returns'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales return details. Please try again.',
    titleKey: 'menu.sales_return',
    descriptionKey: 'page.sales_returns.description',
    breadcrumbs: [
        {
            title: 'Sales Returns',
            titleKey: 'menu.sales_return',
            href: '/sales-returns',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
    },
    columns: salesReturnColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesReturnFilterFields(),
    formComponent: SalesReturnFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales return',
    viewModalComponent: SalesReturnViewModal,
    getDeleteMessage: (item: { return_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete sales return ${item.return_number ?? ''}.`,
    permissionPrefix: 'sales_return',
});
