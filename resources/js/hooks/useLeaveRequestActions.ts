'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type LeaveRequest } from '@/types/hr-leave';
import { useQueryClient } from '@tanstack/react-query';

export type LeaveRequestAction = 'submit' | 'approve' | 'cancel';

const ENDPOINT = '/api/leave-requests';

export function useLeaveRequestActions(
    onSuccess?: (item: LeaveRequest) => void,
) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const { run, processing } = useEntityStatusAction<
        LeaveRequest,
        LeaveRequestAction
    >({
        endpoint: ENDPOINT,
        queryKey: 'leave-requests',
        routeKey: 'ulid',
        successMessages: {
            submit: t('page.hr_leaves.status_done'),
            approve: t('page.hr_leaves.status_done'),
            cancel: t('page.hr_leaves.status_done'),
        },
        failedMessage: t('page.hr_leaves.status_failed'),
        onSuccess: (item) => {
            void queryClient.invalidateQueries({
                queryKey: ['employee-leave-balances'],
            });
            onSuccess?.(item);
        },
    });

    const getActions = (
        item: LeaveRequest,
    ): StatusActionConfig<LeaveRequestAction>[] => {
        if (item.is_locked_by_payroll) {
            return [];
        }

        const confirmLabel = t('page.hr_leaves.confirm_action');
        const actions: StatusActionConfig<LeaveRequestAction>[] = [];

        if (item.status === 'draft' && can('hr_leave.create')) {
            actions.push({
                action: 'submit',
                label: t('page.hr_leaves.action_submit'),
                title: t('page.hr_leaves.confirm_submit_title'),
                description: t('page.hr_leaves.confirm_submit_description'),
                confirmLabel,
            });
        }

        if (item.status === 'pending_approval' && can('hr_leave.approve')) {
            actions.push({
                action: 'approve',
                label: t('page.hr_leaves.action_approve'),
                title: t('page.hr_leaves.confirm_approve_title'),
                description: t('page.hr_leaves.confirm_approve_description'),
                confirmLabel,
            });
        }

        const cancellable = ['draft', 'pending_approval', 'approved'].includes(
            item.status,
        );
        if (cancellable && can('hr_leave.edit')) {
            actions.push({
                action: 'cancel',
                label: t('page.hr_leaves.action_cancel'),
                title: t('page.hr_leaves.confirm_cancel_title'),
                description: t('page.hr_leaves.confirm_cancel_description'),
                confirmLabel,
            });
        }

        return actions;
    };

    return {
        run,
        processing,
        processingLabel: t('page.hr_leaves.processing'),
        getActions,
        canReject: (item: LeaveRequest) =>
            item.status === 'pending_approval' &&
            !item.is_locked_by_payroll &&
            can('hr_leave.approve'),
    };
}
