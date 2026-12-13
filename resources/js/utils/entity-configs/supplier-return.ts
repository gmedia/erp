import { supplierReturnColumns } from '@/components/supplier-returns/SupplierReturnColumns';
import { createSupplierReturnFilterFields } from '@/components/supplier-returns/SupplierReturnFilters';
import { SupplierReturnForm } from '@/components/supplier-returns/SupplierReturnForm';
import { SupplierReturnViewModal } from '@/components/supplier-returns/SupplierReturnViewModal';
import { type SupplierReturn } from '@/types/supplier-return';
import { createComplexEntityConfig } from './shared';

export const supplierReturnConfig = createComplexEntityConfig<SupplierReturn>({
    entityName: 'Supplier Return',
    entityNameKey: 'crud_entity.supplier_return',
    entityNamePlural: 'Supplier Returns',
    description: 'Return received goods to suppliers with stock deduction.',
    apiEndpoint: '/api/supplier-returns',
    exportEndpoint: '/api/supplier-returns/export',
    queryKey: ['supplier-returns'],
    titleKey: 'page.supplier_returns.title',
    descriptionKey: 'page.supplier_returns.description',
    breadcrumbs: [
        {
            title: 'Supplier Returns',
            titleKey: 'menu.supplier_return',
            href: '/supplier-returns',
        },
    ],
    initialFilters: {
        search: '',
        purchase_order_id: '',
        goods_receipt_id: '',
        supplier_id: '',
        warehouse_id: '',
        reason: '',
        status: '',
        return_date_from: '',
        return_date_to: '',
    },
    columns: supplierReturnColumns,
    defaultColumnVisibility: {
        warehouse: false,
        gr_number: false,
        reason: false,
    },
    filterFields: createSupplierReturnFilterFields(),
    formComponent: SupplierReturnForm,
    formType: 'complex',
    entityNameForSearch: 'supplier return',
    viewModalComponent: SupplierReturnViewModal,
    getDeleteMessage: (supplierReturn: { return_number?: string | null }) =>
        `This action cannot be undone. This will delete supplier return ${supplierReturn.return_number || ''}.`,
    permissionPrefix: 'supplier_return',
    identifierKey: 'ulid',
});
