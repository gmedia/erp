import { approvalDelegationColumns } from '@/components/approval-delegations/ApprovalDelegationColumns';
import { createApprovalDelegationFilterFields } from '@/components/approval-delegations/ApprovalDelegationFilters';
import { ApprovalDelegationForm } from '@/components/approval-delegations/ApprovalDelegationForm';
import { ApprovalDelegationViewModal } from '@/components/approval-delegations/ApprovalDelegationViewModal';
import { type ApprovalDelegation } from '@/types/approval-delegation';
import { createComplexEntityConfig } from './shared';

export const approvalDelegationConfig =
    createComplexEntityConfig<ApprovalDelegation>({
        entityName: 'Approval Delegation',
        entityNameKey: 'menu.approval_delegation',
        entityNamePlural: 'Approval Delegations',
        description:
            'Delegations that let another user approve on your behalf for a period.',
        titleKey: 'page.approval_delegations.title',
        descriptionKey: 'page.approval_delegations.description',
        apiEndpoint: '/api/approval-delegations',
        permissionPrefix: 'approval_delegation',
        exportEndpoint: '/api/approval-delegations/export',
        queryKey: ['approval-delegations'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Approval Delegations',
                titleKey: 'page.approval_delegations.title',
                href: '/approval-delegations',
            },
        ],
        initialFilters: {
            search: '',
            delegator_user_id: '',
            delegate_user_id: '',
            is_active: '',
            start_date_from: '',
            start_date_to: '',
        },
        columns: approvalDelegationColumns,
        filterFields: createApprovalDelegationFilterFields(),
        formComponent: ApprovalDelegationForm,
        formType: 'complex',
        entityNameForSearch: 'approval delegation',
        viewModalComponent: ApprovalDelegationViewModal,
        getDeleteMessage: () =>
            `This action cannot be undone. This will permanently delete the selected approval delegation.`,
    });
