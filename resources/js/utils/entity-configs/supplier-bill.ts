import { supplierBillColumns } from '@/components/supplier-bills/SupplierBillColumns';
import { createSupplierBillFilterFields } from '@/components/supplier-bills/SupplierBillFilters';
import { SupplierBillForm } from '@/components/supplier-bills/SupplierBillForm';
import { SupplierBillViewModal } from '@/components/supplier-bills/SupplierBillViewModal';
import { type SupplierBill } from '@/types/supplier-bill';
import { translateRegistered } from '@/utils/errorHandling';
import { createComplexEntityConfig } from './shared';

export const supplierBillConfig = createComplexEntityConfig<SupplierBill>({
    entityName: 'Supplier Bill',
    entityNameKey: 'crud_entity.supplier_bill',
    entityNamePlural: 'Supplier Bills',
    description: 'Supplier invoices that create accounts payable.',
    apiEndpoint: '/api/supplier-bills',
    exportEndpoint: '/api/supplier-bills/export',
    queryKey: ['supplier-bills'],
    titleKey: 'menu.supplier_bill',
    descriptionKey: 'page.supplier_bills.description',
    breadcrumbs: [
        {
            title: 'Supplier Bills',
            titleKey: 'menu.supplier_bill',
            href: '/supplier-bills',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        currency: '',
        bill_date_from: '',
        bill_date_to: '',
        due_date_from: '',
        due_date_to: '',
    },
    columns: supplierBillColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        bill_date: false,
    },
    filterFields: createSupplierBillFilterFields(),
    formComponent: SupplierBillForm,
    formType: 'complex',
    entityNameForSearch: 'supplier bill',
    viewModalComponent: SupplierBillViewModal,
    getDeleteMessage: (bill: { bill_number?: string | null }) =>
        translateRegistered(
            'page.supplier_bills.delete_message',
            'This action cannot be undone. This will delete supplier bill {number}.',
            { number: bill.bill_number || '' },
        ),
    permissionPrefix: 'supplier_bill',
    identifierKey: 'ulid',
});
