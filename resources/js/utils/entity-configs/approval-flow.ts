import { approvalFlowColumns } from '@/components/approval-flows/ApprovalFlowColumns';
import { createApprovalFlowFilterFields } from '@/components/approval-flows/ApprovalFlowFilters';
import { ApprovalFlowForm } from '@/components/approval-flows/ApprovalFlowForm';
import { ApprovalFlowViewModal } from '@/components/approval-flows/ApprovalFlowViewModal';
import { type ApprovalFlow } from '@/types/approval';
import { createComplexEntityConfig } from './shared';

export const approvalFlowConfig = createComplexEntityConfig<ApprovalFlow>({
    entityName: 'Approval Flow',
    entityNameKey: 'menu.approval_flow',
    entityNamePlural: 'Approval Flows',
    description: 'Approval definitions with ordered steps and approvers.',
    titleKey: 'page.approval_flows.title',
    descriptionKey: 'page.approval_flows.description',
    apiEndpoint: '/api/approval-flows',
    permissionPrefix: 'approval_flow',
    exportEndpoint: '/api/approval-flows/export',
    queryKey: ['approval-flows'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Approval Flows',
            titleKey: 'page.approval_flows.title',
            href: '/approval-flows',
        },
    ],
    initialFilters: { search: '', approvable_type: '', is_active: '' },
    columns: approvalFlowColumns,
    filterFields: createApprovalFlowFilterFields(),
    formComponent: ApprovalFlowForm,
    formType: 'complex',
    entityNameForSearch: 'approval flow',
    viewModalComponent: ApprovalFlowViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete the approval flow "${item.name}".`,
});
