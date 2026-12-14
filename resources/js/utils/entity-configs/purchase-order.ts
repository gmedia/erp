import { purchaseOrderColumns } from '@/components/purchase-orders/PurchaseOrderColumns';
import { createPurchaseOrderFilterFields } from '@/components/purchase-orders/PurchaseOrderFilters';
import { PurchaseOrderForm } from '@/components/purchase-orders/PurchaseOrderForm';
import { PurchaseOrderViewModal } from '@/components/purchase-orders/PurchaseOrderViewModal';
import { type PurchaseOrder } from '@/types/purchase-order';
import { createComplexEntityConfig } from './shared';

export const purchaseOrderConfig = createComplexEntityConfig<PurchaseOrder>({
    entityName: 'Purchase Order',
    entityNameKey: 'crud_entity.purchase_order',
    entityNamePlural: 'Purchase Orders',
    description: 'Orders sent to suppliers with receipt and billing progress.',
    apiEndpoint: '/api/purchase-orders',
    exportEndpoint: '/api/purchase-orders/export',
    queryKey: ['purchase-orders'],
    titleKey: 'page.purchase_orders.title',
    descriptionKey: 'page.purchase_orders.description',
    breadcrumbs: [
        {
            title: 'Purchase Orders',
            titleKey: 'menu.purchase_order',
            href: '/purchase-orders',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        warehouse_id: '',
        status: '',
        currency: '',
        order_date_from: '',
        order_date_to: '',
    },
    columns: purchaseOrderColumns,
    defaultColumnVisibility: {
        warehouse: false,
        currency: false,
        expected_delivery_date: false,
    },
    filterFields: createPurchaseOrderFilterFields(),
    formComponent: PurchaseOrderForm,
    formType: 'complex',
    entityNameForSearch: 'purchase order',
    viewModalComponent: PurchaseOrderViewModal,
    getDeleteMessage: (purchaseOrder: { po_number?: string | null }) =>
        `This action cannot be undone. This will delete purchase order ${purchaseOrder.po_number || ''}.`,
    permissionPrefix: 'purchase_order',
    identifierKey: 'ulid',
});
