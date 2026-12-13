import { deliveryOrderColumns } from '@/components/sales/DeliveryOrderColumns';
import { createDeliveryOrderFilterFields } from '@/components/sales/DeliveryOrderFilters';
import { DeliveryOrderFormDialog } from '@/components/sales/DeliveryOrderFormDialog';
import { DeliveryOrderViewModal } from '@/components/sales/DeliveryOrderViewModal';
import { type DeliveryOrder } from '@/types/delivery-order';
import { createComplexEntityConfig } from './shared';

export const deliveryOrderConfig = createComplexEntityConfig<DeliveryOrder>({
    entityName: 'Delivery Orders',
    entityNameKey: 'menu.delivery_order',
    entityNamePlural: 'Delivery Orders',
    description:
        'Goods issued from a warehouse against a sales order, with COGS posting.',
    apiEndpoint: '/api/delivery-orders',
    exportEndpoint: '',
    queryKey: ['delivery-orders'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load delivery order details. Please try again.',
    titleKey: 'menu.delivery_order',
    descriptionKey: 'page.delivery_orders.description',
    breadcrumbs: [
        {
            title: 'Delivery Orders',
            titleKey: 'menu.delivery_order',
            href: '/delivery-orders',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
        customer_id: '',
    },
    columns: deliveryOrderColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createDeliveryOrderFilterFields(),
    formComponent: DeliveryOrderFormDialog,
    formType: 'complex',
    entityNameForSearch: 'delivery order',
    viewModalComponent: DeliveryOrderViewModal,
    getDeleteMessage: (item: { delivery_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete delivery order ${item.delivery_number}.`,
    permissionPrefix: 'delivery_order',
});
