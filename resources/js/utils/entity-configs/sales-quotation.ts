import { salesQuotationColumns } from '@/components/sales/SalesQuotationColumns';
import { createSalesQuotationFilterFields } from '@/components/sales/SalesQuotationFilters';
import { SalesQuotationFormDialog } from '@/components/sales/SalesQuotationFormDialog';
import { SalesQuotationViewModal } from '@/components/sales/SalesQuotationViewModal';
import { type SalesQuotation } from '@/types/sales-quotation';
import { createComplexEntityConfig } from './shared';

export const salesQuotationConfig = createComplexEntityConfig<SalesQuotation>({
    entityName: 'Sales Quotations',
    entityNameKey: 'menu.sales_quotation',
    entityNamePlural: 'Sales Quotations',
    description: 'Priced offers sent to customers before a sales order.',
    apiEndpoint: '/api/sales-quotations',
    exportEndpoint: '',
    queryKey: ['sales-quotations'],
    draftPrefillType: 'sales_quotation',
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales quotation details. Please try again.',
    titleKey: 'menu.sales_quotation',
    descriptionKey: 'page.sales_quotations.description',
    breadcrumbs: [
        {
            title: 'Sales Quotations',
            titleKey: 'menu.sales_quotation',
            href: '/sales-quotations',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
    },
    columns: salesQuotationColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesQuotationFilterFields(),
    formComponent: SalesQuotationFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales quotation',
    viewModalComponent: SalesQuotationViewModal,
    getDeleteMessage: (item: { quotation_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete quotation ${item.quotation_number}.`,
    permissionPrefix: 'sales_quotation',
});
