import { arReceiptColumns } from '@/components/ar-receipts/ArReceiptColumns';
import { createArReceiptFilterFields } from '@/components/ar-receipts/ArReceiptFilters';
import { ArReceiptForm } from '@/components/ar-receipts/ArReceiptForm';
import { ArReceiptViewModal } from '@/components/ar-receipts/ArReceiptViewModal';
import { type ArReceipt } from '@/types/ar-receipt';
import { createComplexEntityConfig } from './shared';

export const arReceiptConfig = createComplexEntityConfig<ArReceipt>({
    entityName: 'AR Receipt',
    entityNameKey: 'crud_entity.ar_receipt',
    entityNamePlural: 'AR Receipts',
    description: 'Customer payments allocated against outstanding invoices.',
    apiEndpoint: '/api/ar-receipts',
    exportEndpoint: '/api/ar-receipts/export',
    queryKey: ['ar-receipts'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load AR receipt details. Please try again.',
    titleKey: 'menu.ar_receipt',
    descriptionKey: 'page.ar_receipts.description',
    breadcrumbs: [
        {
            title: 'AR Receipts',
            titleKey: 'menu.ar_receipt',
            href: '/ar-receipts',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
        payment_method: '',
        currency: '',
        receipt_date_from: '',
        receipt_date_to: '',
    },
    columns: arReceiptColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        payment_method: false,
        total_unallocated: false,
    },
    filterFields: createArReceiptFilterFields(),
    formComponent: ArReceiptForm,
    formType: 'complex',
    entityNameForSearch: 'ar receipt',
    viewModalComponent: ArReceiptViewModal,
    getDeleteMessage: (item: { receipt_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete receipt ${item.receipt_number}.`,
    permissionPrefix: 'ar_receipt',
});
