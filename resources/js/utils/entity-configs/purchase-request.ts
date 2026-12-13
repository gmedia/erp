import { purchaseRequestColumns } from '@/components/purchase-requests/PurchaseRequestColumns';
import { createPurchaseRequestFilterFields } from '@/components/purchase-requests/PurchaseRequestFilters';
import { PurchaseRequestForm } from '@/components/purchase-requests/PurchaseRequestForm';
import { PurchaseRequestViewModal } from '@/components/purchase-requests/PurchaseRequestViewModal';
import { type PurchaseRequest } from '@/types/purchase-request';
import { createComplexEntityConfig } from './shared';

export const purchaseRequestConfig = createComplexEntityConfig<PurchaseRequest>(
    {
        entityName: 'Purchase Request',
        entityNameKey: 'crud_entity.purchase_request',
        entityNamePlural: 'Purchase Requests',
        description:
            'Internal requests for goods before a purchase order is raised.',
        apiEndpoint: '/api/purchase-requests',
        exportEndpoint: '/api/purchase-requests/export',
        queryKey: ['purchase-requests'],
        draftPrefillType: 'purchase_request',
        titleKey: 'page.purchase_requests.title',
        descriptionKey: 'page.purchase_requests.description',
        breadcrumbs: [
            {
                title: 'Purchase Requests',
                titleKey: 'menu.purchase_request',
                href: '/purchase-requests',
            },
        ],
        initialFilters: {
            search: '',
            branch_id: '',
            department_id: '',
            requested_by: '',
            priority: '',
            status: '',
            request_date_from: '',
            request_date_to: '',
        },
        columns: purchaseRequestColumns,
        defaultColumnVisibility: {
            branch: false,
            department: false,
            requester: false,
            required_date: false,
        },
        filterFields: createPurchaseRequestFilterFields(),
        formComponent: PurchaseRequestForm,
        formType: 'complex',
        entityNameForSearch: 'purchase request',
        viewModalComponent: PurchaseRequestViewModal,
        getDeleteMessage: (purchaseRequest: { pr_number?: string | null }) =>
            `This action cannot be undone. This will cancel purchase request ${purchaseRequest.pr_number || ''}.`,
        permissionPrefix: 'purchase_request',
        identifierKey: 'ulid',
    },
);
