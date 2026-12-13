import { salesOrderColumns } from '@/components/sales/SalesOrderColumns';
import { createSalesOrderFilterFields } from '@/components/sales/SalesOrderFilters';
import { SalesOrderFormDialog } from '@/components/sales/SalesOrderFormDialog';
import { SalesOrderViewModal } from '@/components/sales/SalesOrderViewModal';
import { type SalesOrder } from '@/types/sales-order';
import { createComplexEntityConfig } from './shared';

export const salesOrderConfig = createComplexEntityConfig<SalesOrder>({
    entityName: 'Sales Orders',
    entityNameKey: 'menu.sales_order',
    entityNamePlural: 'Sales Orders',
    description:
        'Confirmed customer orders for goods and services, with milestone billing.',
    apiEndpoint: '/api/sales-orders',
    exportEndpoint: '',
    queryKey: ['sales-orders'],
    draftPrefillType: 'sales_order',
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales order details. Please try again.',
    titleKey: 'menu.sales_order',
    descriptionKey: 'page.sales_orders.description',
    breadcrumbs: [
        {
            title: 'Sales Orders',
            titleKey: 'menu.sales_order',
            href: '/sales-orders',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
    },
    columns: salesOrderColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesOrderFilterFields(),
    formComponent: SalesOrderFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales order',
    viewModalComponent: SalesOrderViewModal,
    getDeleteMessage: (item: { order_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete order ${item.order_number}.`,
    permissionPrefix: 'sales_order',
});
