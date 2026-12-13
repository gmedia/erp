import { apPaymentColumns } from '@/components/ap-payments/ApPaymentColumns';
import { createApPaymentFilterFields } from '@/components/ap-payments/ApPaymentFilters';
import { ApPaymentForm } from '@/components/ap-payments/ApPaymentForm';
import { ApPaymentViewModal } from '@/components/ap-payments/ApPaymentViewModal';
import { type ApPayment } from '@/types/ap-payment';
import { createComplexEntityConfig } from './shared';

export const apPaymentConfig = createComplexEntityConfig<ApPayment>({
    entityName: 'AP Payment',
    entityNameKey: 'crud_entity.ap_payment',
    entityNamePlural: 'AP Payments',
    description: 'Payments to suppliers allocated against outstanding bills.',
    apiEndpoint: '/api/ap-payments',
    exportEndpoint: '/api/ap-payments/export',
    queryKey: ['ap-payments'],
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load AP payment details. Please try again.',
    titleKey: 'menu.ap_payment',
    descriptionKey: 'page.ap_payments.description',
    breadcrumbs: [
        {
            title: 'AP Payments',
            titleKey: 'menu.ap_payment',
            href: '/ap-payments',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        payment_method: '',
        currency: '',
        payment_date_from: '',
        payment_date_to: '',
    },
    columns: apPaymentColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        payment_method: false,
        total_unallocated: false,
    },
    filterFields: createApPaymentFilterFields(),
    formComponent: ApPaymentForm,
    formType: 'complex',
    entityNameForSearch: 'AP payment',
    viewModalComponent: ApPaymentViewModal,
    getDeleteMessage: (payment: { payment_number?: string | null }) =>
        `This action cannot be undone. This will delete AP payment ${payment.payment_number || ''}.`,
    permissionPrefix: 'ap_payment',
    identifierKey: 'ulid',
});
